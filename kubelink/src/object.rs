//! Reads, changes and actions on single objects, and the question what a credential may do.

use std::collections::BTreeMap;
use std::sync::Arc;
use std::time::{Duration, SystemTime};

use futures::{StreamExt, TryStreamExt, stream};
use http::Method;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use tokio::time::{Instant, sleep};

use crate::cluster::{Cluster, JSON};
use crate::discovery::{Discovery, Offer};
use crate::error::{Code, Conflict, Error};
use crate::session::Session;
use crate::store::{Resource, trim};
use crate::watch::encode;

const MANAGER: &str = "coolify";
const APPLY: &str = "application/apply-patch+yaml";
const MERGE: &str = "application/merge-patch+json";
/// Lists with a name key, such as the containers of a pod, are merged by name.
const STRATEGIC: &str = "application/strategic-merge-patch+json";
const MAX_MANIFESTS: usize = 500;
const MAX_CHECKS: usize = 100;
const MAX_LABELS: usize = 50;
const MAX_IMAGE: usize = 512;
/// How long a new kind may take until the API server offers it.
const NEW_KIND: Duration = Duration::from_secs(10);

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Target {
    pub api_version: String,
    pub kind: String,
    #[serde(default)]
    pub namespace: Option<String>,
    pub name: String,
}

fn name(value: &str) -> Result<String, Error> {
    if value.is_empty()
        || value.len() > 253
        || matches!(value, "." | "..")
        || value.contains(['/', '%'])
    {
        return Err(Error::invalid("The name of an object is not valid."));
    }
    Ok(encode(value))
}

impl Target {
    pub fn path(&self, resource: &Resource) -> Result<String, Error> {
        let namespace = match (&self.namespace, resource.namespaced) {
            (_, false) => None,
            (Some(namespace), true) => Some(name(namespace)?),
            (None, true) => return Err(Error::invalid("The object needs a namespace.")),
        };
        Ok(format!(
            "{}/{}",
            resource.path(namespace.as_deref()),
            name(&self.name)?
        ))
    }

    fn find(&self, found: &Discovery) -> Option<Offer> {
        let same = |o: &&Offer| {
            o.resource.kind == self.kind && o.resource.api_version() == self.api_version
        };
        found.resources.iter().find(same).cloned()
    }

    pub async fn resolve(&self, session: &Session) -> Result<Offer, Error> {
        if let Some(offer) = self.find(&*session.discovery().await?) {
            return Ok(offer);
        }
        let found = session.rediscover().await?;
        self.find(&found).ok_or_else(|| {
            let text = format!(
                "The cluster does not have {} {}.",
                self.api_version, self.kind
            );
            Error::new(Code::NotFound, text)
        })
    }
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Read {
    pub target: Target,
    /// Also the contents of a Secret or a ConfigMap.
    #[serde(default)]
    pub contents: bool,
    /// The whole object for an editor, with the values of a Secret hidden.
    #[serde(default)]
    pub editable: bool,
}

pub async fn read(session: &Session, request: Read) -> Result<Value, Error> {
    let resource = request.target.resolve(session).await?.resource;
    let mut object = session
        .cluster()
        .get(&request.target.path(&resource)?)
        .await?;
    if request.editable {
        editable(&resource, &mut object);
    } else if request.contents {
        strip(&mut object);
    } else {
        trim(&resource, &mut object);
    }
    Ok(object)
}

fn strip(object: &mut Value) {
    if let Some(metadata) = object["metadata"].as_object_mut() {
        metadata.remove("managedFields");
    }
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Apply {
    pub manifests: Vec<Value>,
    /// Take fields that other managers own.
    #[serde(default)]
    pub force: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Outcome {
    Created,
    Changed,
    Unchanged,
    Failed,
    /// An earlier manifest failed, so this one was not sent.
    Skipped,
    /// Its namespace or its kind does not exist before the real run, so the cluster cannot check it.
    Unchecked,
}

#[derive(Debug, Serialize)]
pub struct Applied {
    pub api_version: String,
    pub kind: String,
    pub namespace: Option<String>,
    pub name: String,
    pub outcome: Outcome,
    pub uid: Option<String>,
    pub resource_version: Option<String>,
    pub code: Option<Code>,
    pub error: Option<String>,
    pub conflicts: Vec<Conflict>,
    /// Only for a dry run: the object as it is, and as it would be. Secrets show only which values differ.
    pub before: Option<Value>,
    pub after: Option<Value>,
}

/// The kinds and namespaces that a set of manifests creates itself.
#[derive(Default)]
struct New {
    namespaces: Vec<String>,
    kinds: Vec<(String, String)>,
}

impl New {
    fn learn(&mut self, target: &Target, manifest: &Value) {
        match (target.api_version.as_str(), target.kind.as_str()) {
            ("v1", "Namespace") => self.namespaces.push(target.name.clone()),
            ("apiextensions.k8s.io/v1", "CustomResourceDefinition") => {
                let spec = &manifest["spec"];
                let text = |v: &Value| v.as_str().unwrap_or_default().to_owned();
                for version in spec["versions"].as_array().into_iter().flatten() {
                    let api = format!("{}/{}", text(&spec["group"]), text(&version["name"]));
                    self.kinds.push((api, text(&spec["names"]["kind"])));
                }
            }
            _ => {}
        }
    }

    fn has_kind(&self, target: &Target) -> bool {
        self.kinds
            .iter()
            .any(|(api, kind)| *api == target.api_version && *kind == target.kind)
    }

    fn has_namespace(&self, target: &Target) -> bool {
        target
            .namespace
            .as_ref()
            .is_some_and(|n| self.namespaces.contains(n))
    }
}

fn target(manifest: &Value) -> Result<Target, Error> {
    let text = |v: &Value| v.as_str().filter(|t| !t.is_empty()).map(str::to_owned);
    let metadata = &manifest["metadata"];
    match (
        text(&manifest["apiVersion"]),
        text(&manifest["kind"]),
        text(&metadata["name"]),
    ) {
        (Some(api_version), Some(kind), Some(name)) => Ok(Target {
            api_version,
            kind,
            namespace: text(&metadata["namespace"]),
            name,
        }),
        _ => Err(Error::invalid(
            "A manifest needs an apiVersion, a kind and a name.",
        )),
    }
}

/// Applies the manifests in their order and stops at the first failure. A dry run checks all of them.
pub async fn apply(session: &Session, request: Apply, dry: bool) -> Result<Vec<Applied>, Error> {
    if request.manifests.len() > MAX_MANIFESTS {
        return Err(Error::invalid(format!(
            "At most {MAX_MANIFESTS} manifests at once."
        )));
    }
    // All of them must be well formed before the first is sent.
    let targets = request
        .manifests
        .iter()
        .map(target)
        .collect::<Result<Vec<_>, _>>()?;
    let (mut results, mut new, mut stopped) = (Vec::new(), New::default(), false);
    for (target, manifest) in targets.into_iter().zip(request.manifests) {
        let mut result = Applied {
            api_version: target.api_version.clone(),
            kind: target.kind.clone(),
            namespace: target.namespace.clone(),
            name: target.name.clone(),
            outcome: Outcome::Skipped,
            uid: None,
            resource_version: None,
            code: None,
            error: None,
            conflicts: Vec::new(),
            before: None,
            after: None,
        };
        if !stopped {
            let copy = manifest.clone();
            if let Err(error) = one(
                session,
                &target,
                copy,
                request.force,
                dry,
                &new,
                &mut result,
            )
            .await
            {
                result.outcome = Outcome::Failed;
                result.code = Some(error.code);
                result.error = Some(error.message);
                result.conflicts = error.conflicts;
                stopped = !dry;
            }
        }
        new.learn(&target, &manifest);
        results.push(result);
    }
    Ok(results)
}

async fn one(
    session: &Session,
    target: &Target,
    mut manifest: Value,
    force: bool,
    dry: bool,
    new: &New,
    result: &mut Applied,
) -> Result<(), Error> {
    let start = Instant::now();
    let offer = loop {
        match target.resolve(session).await {
            Err(e) if e.code == Code::NotFound && new.has_kind(target) => {
                if dry {
                    result.outcome = Outcome::Unchecked;
                    return Ok(());
                }
                if start.elapsed() > NEW_KIND {
                    return Err(e);
                }
                sleep(Duration::from_millis(250)).await;
            }
            offer => break offer?,
        }
    };
    let resource = offer.resource;
    if let Some(metadata) = manifest["metadata"].as_object_mut() {
        // The API server does not take what only it may write.
        for field in [
            "managedFields",
            "creationTimestamp",
            "generation",
            "selfLink",
        ] {
            metadata.remove(field);
        }
        if !resource.namespaced {
            metadata.remove("namespace");
            result.namespace = None;
        }
    }
    let path = target.path(&resource)?;
    let cluster = session.cluster();
    let before = match cluster.get(&path).await {
        Ok(object) => Some(object),
        Err(e) if e.code == Code::NotFound => None,
        Err(e) => return Err(e),
    };
    let query = format!(
        "{path}?fieldManager={MANAGER}&force={force}{}",
        if dry { "&dryRun=All" } else { "" }
    );
    let sent = cluster
        .send(
            Method::PATCH,
            &query,
            APPLY,
            manifest.to_string().into_bytes(),
        )
        .await;
    let after = match sent {
        Err(e) if dry && e.code == Code::NotFound && new.has_namespace(target) => {
            result.outcome = Outcome::Unchecked;
            return Ok(());
        }
        sent => sent?,
    };
    let text = |v: &Value| v.as_str().map(str::to_owned);
    result.uid = text(&after["metadata"]["uid"]);
    result.resource_version = text(&after["metadata"]["resourceVersion"]);
    result.outcome = match &before {
        None => Outcome::Created,
        Some(before) if essence(before) == essence(&after) => Outcome::Unchanged,
        Some(_) => Outcome::Changed,
    };
    if dry {
        let (mut before, mut after) = (before, after);
        conceal(&resource, before.as_mut(), &mut after);
        result.before = before;
        result.after = Some(after);
    }
    Ok(())
}

/// What a value of a Secret is in an editor. Sent back, it means the value as it is.
const HIDDEN: &str = "(hidden)";
const LAST_APPLIED: &str = "kubectl.kubernetes.io/last-applied-configuration";

fn is_secret(resource: &Resource) -> bool {
    resource.group.is_empty() && resource.plural == "secrets"
}

fn editable(resource: &Resource, object: &mut Value) {
    strip(object);
    if let Some(annotations) = object["metadata"]["annotations"].as_object_mut() {
        annotations.remove(LAST_APPLIED);
    }
    if is_secret(resource)
        && let Some(data) = object.get_mut("data").and_then(Value::as_object_mut)
    {
        data.values_mut().for_each(|value| *value = HIDDEN.into());
    }
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Replace {
    pub target: Target,
    /// The object that the person saw. A new object with the same name is another one.
    pub uid: String,
    /// The version that the person saw. A change after it stops the edit.
    pub resource_version: String,
    pub manifest: Value,
}

/// Puts an edited object in the place of the one that the person saw.
pub async fn replace(session: &Session, request: Replace, dry: bool) -> Result<Applied, Error> {
    let Replace {
        target: seen,
        uid,
        resource_version,
        mut manifest,
    } = request;
    if uid.is_empty() || resource_version.is_empty() {
        return Err(Error::invalid("An edit needs the uid and the version."));
    }
    let now = target(&manifest)?;
    let resource = seen.resolve(session).await?.resource;
    let same_place = !resource.namespaced || now.namespace == seen.namespace;
    if (&now.api_version, &now.kind, &now.name) != (&seen.api_version, &seen.kind, &seen.name)
        || !same_place
    {
        return Err(Error::invalid(
            "An edit cannot change the kind, the name or the namespace of an object.",
        ));
    }
    let path = seen.path(&resource)?;
    let cluster = session.cluster();
    let before = cluster.get(&path).await?;
    changed(&uid, before["metadata"]["uid"].as_str())?;
    changed(
        &resource_version,
        before["metadata"]["resourceVersion"].as_str(),
    )?;
    keep(&resource, &before, &mut manifest)?;
    let dry = if dry { "&dryRun=All" } else { "" };
    let query = format!("{path}?fieldManager={MANAGER}{dry}");
    let after = cluster
        .send(Method::PUT, &query, JSON, manifest.to_string().into_bytes())
        .await?;
    let text = |v: &Value| v.as_str().map(str::to_owned);
    let outcome = if essence(&before) == essence(&after) {
        Outcome::Unchanged
    } else {
        Outcome::Changed
    };
    let (uid, resource_version) = (
        text(&after["metadata"]["uid"]),
        text(&after["metadata"]["resourceVersion"]),
    );
    let (mut before, mut after) = (Some(before), after);
    conceal(&resource, before.as_mut(), &mut after);
    Ok(Applied {
        api_version: seen.api_version,
        kind: seen.kind,
        namespace: seen.namespace.filter(|_| resource.namespaced),
        name: seen.name,
        outcome,
        uid,
        resource_version,
        code: None,
        error: None,
        conflicts: Vec::new(),
        before,
        after: Some(after),
    })
}

/// Puts back what an editor does not see, and what decides about the object but is not a part of it.
fn keep(resource: &Resource, before: &Value, manifest: &mut Value) -> Result<(), Error> {
    let old = &before["metadata"];
    let metadata = manifest["metadata"]
        .as_object_mut()
        .ok_or_else(|| Error::invalid("The metadata is not valid."))?;
    metadata.remove("managedFields");
    for field in [
        "uid",
        "resourceVersion",
        "generation",
        "creationTimestamp",
        "selfLink",
        "ownerReferences",
        "finalizers",
        "generateName",
        "namespace",
    ] {
        match old.get(field) {
            Some(value) => metadata.insert(field.into(), value.clone()),
            None => metadata.remove(field),
        };
    }
    let annotations = metadata.entry("annotations").or_insert(Value::Null);
    if annotations.is_null() {
        *annotations = json!({});
    }
    let annotations = annotations
        .as_object_mut()
        .ok_or_else(|| Error::invalid("The annotations are not valid."))?;
    match old["annotations"].get(LAST_APPLIED) {
        Some(value) => annotations.insert(LAST_APPLIED.into(), value.clone()),
        None => annotations.remove(LAST_APPLIED),
    };
    if let Some(object) = manifest.as_object_mut() {
        match before.get("status") {
            Some(status) => object.insert("status".into(), status.clone()),
            None => object.remove("status"),
        };
    }
    if !is_secret(resource) {
        return Ok(());
    }
    let values = manifest.get_mut("data").and_then(Value::as_object_mut);
    for (key, value) in values.into_iter().flatten() {
        if value.as_str() == Some(HIDDEN) {
            *value = before["data"].get(key).cloned().ok_or_else(|| {
                Error::invalid(format!("The value of {key} is not known. Write it."))
            })?;
        }
    }
    Ok(())
}

/// The part of an object that people decide about.
fn essence(object: &Value) -> Value {
    let mut object = object.clone();
    if let Some(map) = object.as_object_mut() {
        map.remove("status");
    }
    if let Some(metadata) = object["metadata"].as_object_mut() {
        for field in ["managedFields", "resourceVersion", "generation"] {
            metadata.remove(field);
        }
    }
    object
}

/// Shows which values of a Secret differ, but none of the values.
fn conceal(resource: &Resource, mut before: Option<&mut Value>, after: &mut Value) {
    for object in before.iter_mut().map(|b| &mut **b).chain([&mut *after]) {
        strip(object);
        if let Some(annotations) = object["metadata"]["annotations"].as_object_mut() {
            annotations.remove(LAST_APPLIED);
        }
    }
    if !is_secret(resource) {
        return;
    }
    for field in ["data", "stringData"] {
        let empty = Map::new();
        let old = before
            .as_ref()
            .and_then(|b| b[field].as_object())
            .unwrap_or(&empty)
            .clone();
        if let Some(values) = after.get_mut(field).and_then(Value::as_object_mut) {
            for (key, value) in values {
                let same = old.get(key) == Some(value);
                *value = if same { "(hidden)" } else { "(hidden, new)" }.into();
            }
        }
        let values = before.as_mut().and_then(|b| b.get_mut(field));
        for (_, value) in values.and_then(Value::as_object_mut).into_iter().flatten() {
            *value = "(hidden)".into();
        }
    }
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Act {
    pub target: Target,
    /// The object that the person saw. A new object with the same name is another one.
    pub uid: String,
    /// The version that the person saw, when a change after it must stop the action.
    #[serde(default)]
    pub resource_version: Option<String>,
    pub action: Action,
}

#[derive(Debug, Deserialize)]
#[serde(tag = "type", rename_all = "snake_case", deny_unknown_fields)]
pub enum Action {
    Restart,
    Scale {
        replicas: u32,
    },
    Pause,
    Resume,
    Cordon,
    Uncordon,
    /// Removes a pod only when its disruption budget allows it.
    Evict,
    Delete {
        #[serde(default)]
        grace_seconds: Option<u32>,
        #[serde(default)]
        orphan: bool,
    },
    /// Sets labels, and removes those with a null value.
    Label {
        labels: BTreeMap<String, Option<String>>,
    },
    /// Adds a container with a shell to a running pod. It shares the processes of `target`.
    Debug {
        name: String,
        image: String,
        target: String,
    },
    /// Changes what a container of a running pod gets, without a restart. A null takes the amount away.
    Resize {
        container: String,
        #[serde(default)]
        requests: BTreeMap<String, Option<String>>,
        #[serde(default)]
        limits: BTreeMap<String, Option<String>>,
    },
}

#[derive(Debug, Serialize)]
pub struct Receipt {
    pub uid: String,
    /// Null when the object is gone or only its part was changed.
    pub resource_version: Option<String>,
}

fn changed(left: &str, right: Option<&str>) -> Result<(), Error> {
    if Some(left) == right {
        return Ok(());
    }
    Err(Error::new(
        Code::Conflict,
        "The object changed since it was shown.",
    ))
}

/// A name that is a DNS label: lower case letters, digits and dashes, at most 63.
fn dns_label(text: &str) -> bool {
    let edge = |c: Option<char>| c.is_some_and(|c| c.is_ascii_lowercase() || c.is_ascii_digit());
    text.len() <= 63
        && edge(text.chars().next())
        && edge(text.chars().next_back())
        && text.chars().all(|c| edge(Some(c)) || c == '-')
}

/// The name part of a label key, and a label value when it is not empty.
fn label_text(text: &str) -> bool {
    let edge = |c: Option<char>| c.is_some_and(|c| c.is_ascii_alphanumeric());
    text.len() <= 63
        && edge(text.chars().next())
        && edge(text.chars().next_back())
        && text
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '-' | '_' | '.'))
}

fn label_key(key: &str) -> bool {
    match key.split_once('/') {
        Some((prefix, name)) => {
            prefix.len() <= 253 && prefix.split('.').all(dns_label) && label_text(name)
        }
        None => label_text(key),
    }
}

/// A positive amount, such as 250m or 1.5Gi.
fn quantity(text: &str) -> bool {
    text.len() <= 32
        && text.starts_with(|c: char| c.is_ascii_digit())
        && text.chars().all(|c| c.is_ascii_alphanumeric() || c == '.')
}

/// What the cluster would refuse anyway, but here with a message that says why, and without a trip.
fn check(action: &Action) -> Result<(), Error> {
    match action {
        Action::Label { labels } => {
            if labels.is_empty() || labels.len() > MAX_LABELS {
                return Err(Error::invalid(format!(
                    "Give from 1 to {MAX_LABELS} labels."
                )));
            }
            let value =
                |v: &Option<String>| v.as_deref().is_none_or(|v| v.is_empty() || label_text(v));
            if !labels.iter().all(|(k, v)| label_key(k) && value(v)) {
                return Err(Error::invalid("A label is not valid."));
            }
        }
        Action::Debug {
            name,
            image,
            target,
        } => {
            if !dns_label(name) || !dns_label(target) {
                return Err(Error::invalid("The name of a container is not valid."));
            }
            if image.is_empty() || image.len() > MAX_IMAGE || image.chars().any(char::is_whitespace)
            {
                return Err(Error::invalid("The image is not valid."));
            }
        }
        Action::Resize {
            container,
            requests,
            limits,
        } => {
            if !dns_label(container) {
                return Err(Error::invalid("The name of a container is not valid."));
            }
            let mut amounts = requests.iter().chain(limits).peekable();
            let ok = amounts.peek().is_some()
                && amounts.all(|(kind, amount)| {
                    // Only these two can change while a container runs.
                    matches!(kind.as_str(), "cpu" | "memory")
                        && amount.as_deref().is_none_or(quantity)
                });
            if !ok {
                return Err(Error::invalid("Give amounts of cpu and memory."));
            }
        }
        _ => {}
    }
    Ok(())
}

pub async fn act(session: &Session, request: Act) -> Result<Receipt, Error> {
    let Act {
        target,
        uid,
        resource_version,
        action,
    } = request;
    if uid.is_empty() {
        return Err(Error::invalid("The uid is missing."));
    }
    check(&action)?;
    let offer = target.resolve(session).await?;
    let path = target.path(&offer.resource)?;
    let kind = match offer.resource.group.as_str() {
        "" | "apps" | "batch" => offer.resource.kind.as_str(),
        _ => "",
    };
    let cluster = session.cluster();
    let spec = |field: &str, value: Value| json!({"spec": {field: value}});
    let stop = matches!(action, Action::Pause | Action::Cordon);
    let change = match (&action, kind) {
        (Action::Restart, "Deployment" | "StatefulSet" | "DaemonSet") => {
            let seconds = SystemTime::now().duration_since(SystemTime::UNIX_EPOCH);
            let stamp = k8s_openapi::jiff::Timestamp::from_second(
                seconds.map_or(0, |s| i64::try_from(s.as_secs()).unwrap_or(0)),
            )
            .unwrap_or_default();
            let annotations = json!({"kubectl.kubernetes.io/restartedAt": stamp.to_string()});
            json!({"spec": {"template": {"metadata": {"annotations": annotations}}}})
        }
        (Action::Pause | Action::Resume, "Deployment") => spec("paused", stop.into()),
        (Action::Pause | Action::Resume, "CronJob" | "Job") => spec("suspend", stop.into()),
        (Action::Cordon | Action::Uncordon, "Node") => spec("unschedulable", stop.into()),
        (Action::Scale { replicas }, _) if offer.subresources.iter().any(|s| s == "scale") => {
            return scale(cluster, &path, &uid, resource_version, *replicas).await;
        }
        (Action::Evict, "Pod") => {
            let eviction = json!({
                "apiVersion": "policy/v1", "kind": "Eviction",
                "metadata": {"name": target.name, "namespace": target.namespace},
                "deleteOptions": {"preconditions": preconditions(&uid, &resource_version)},
            });
            let body = eviction.to_string().into_bytes();
            cluster
                .send(Method::POST, &format!("{path}/eviction"), JSON, body)
                .await?;
            return Ok(Receipt {
                uid,
                resource_version: None,
            });
        }
        (
            Action::Delete {
                grace_seconds,
                orphan,
            },
            _,
        ) => {
            let mut options = json!({
                "apiVersion": "v1", "kind": "DeleteOptions",
                "preconditions": preconditions(&uid, &resource_version),
                "propagationPolicy": if *orphan { "Orphan" } else { "Background" },
            });
            if let Some(seconds) = grace_seconds {
                options["gracePeriodSeconds"] = (*seconds).into();
            }
            let body = options.to_string().into_bytes();
            cluster.send(Method::DELETE, &path, JSON, body).await?;
            return Ok(Receipt {
                uid,
                resource_version: None,
            });
        }
        (Action::Label { labels }, _) => json!({"metadata": {"labels": labels}}),
        (
            Action::Debug {
                name,
                image,
                target,
            },
            "Pod",
        ) => {
            let pod = cluster.get(&path).await?;
            changed(&uid, pod["metadata"]["uid"].as_str())?;
            // Without a terminal and without input: the person attaches afterwards.
            let container = json!({
                "name": name, "image": image, "targetContainerName": target,
                "command": ["sh", "-c", "sleep 28800"],
                "securityContext": identity(&pod, target)?,
            });
            json!({"spec": {"ephemeralContainers": [container]}})
        }
        (
            Action::Resize {
                container,
                requests,
                limits,
            },
            "Pod",
        ) => {
            if !offer.subresources.iter().any(|s| s == "resize") {
                return Err(Error::invalid(
                    "This cluster cannot resize a running pod. It needs Kubernetes 1.33 or later.",
                ));
            }
            let mut resources = json!({});
            for (kind, amounts) in [("requests", requests), ("limits", limits)] {
                if !amounts.is_empty() {
                    resources[kind] = json!(amounts);
                }
            }
            json!({"spec": {"containers": [{"name": container, "resources": resources}]}})
        }
        _ => {
            let text = format!("A {} cannot do this.", offer.resource.kind);
            return Err(Error::invalid(text));
        }
    };
    // The API server refuses the change when the uid or the version is another one.
    let mut patch = change;
    patch["metadata"]["uid"] = uid.as_str().into();
    if let Some(version) = &resource_version {
        patch["metadata"]["resourceVersion"] = version.as_str().into();
    }
    let (path, content) = match action {
        Action::Debug { .. } => (format!("{path}/ephemeralcontainers"), STRATEGIC),
        Action::Resize { .. } => (format!("{path}/resize"), STRATEGIC),
        _ => (path, MERGE),
    };
    let query = format!("{path}?fieldManager={MANAGER}");
    let after = cluster
        .send(
            Method::PATCH,
            &query,
            content,
            patch.to_string().into_bytes(),
        )
        .await;
    let after = after.map_err(|e| immutable_uid(e, &uid))?;
    Ok(Receipt {
        uid,
        resource_version: after["metadata"]["resourceVersion"]
            .as_str()
            .map(str::to_owned),
    })
}

/// The user and the capabilities of the target, and never more: with less, the kernel does not show the files of
/// the target. What makes a container privileged is not taken over.
fn identity(pod: &Value, target: &str) -> Result<Value, Error> {
    let named = |list: &Value| -> Option<Value> {
        let all = list.as_array()?;
        all.iter().find(|c| c["name"] == target).cloned()
    };
    let (spec, status) = (&pod["spec"], &pod["status"]);
    let found = ["containers", "initContainers"]
        .iter()
        .find_map(|list| named(&spec[*list]));
    let Some(container) = found else {
        return Err(Error::invalid("The pod has no such container."));
    };
    let theirs = &container["securityContext"];
    let state = ["containerStatuses", "initContainerStatuses"]
        .iter()
        .find_map(|list| named(&status[*list]))
        .unwrap_or_default();
    let mut own = json!({
        "allowPrivilegeEscalation": false,
        "capabilities": if theirs["privileged"] == true { json!({"drop": ["ALL"]}) } else { theirs["capabilities"].clone() },
    });
    // The image can decide the user. Only the status tells which one it is.
    for (field, seen) in [("runAsUser", "uid"), ("runAsGroup", "gid")] {
        let seen = &state["user"]["linux"][seen];
        own[field] = if seen.is_null() {
            theirs[field].clone()
        } else {
            seen.clone()
        };
    }
    for field in [
        "runAsNonRoot",
        "seccompProfile",
        "seLinuxOptions",
        "appArmorProfile",
    ] {
        own[field] = theirs[field].clone();
    }
    if let Some(fields) = own.as_object_mut() {
        fields.retain(|_, value| !value.is_null());
    }
    Ok(own)
}

/// Some versions report another uid as a change of a field that cannot change.
fn immutable_uid(error: Error, uid: &str) -> Error {
    if error.code == Code::Invalid
        && error.message.contains("metadata.uid")
        && error.message.contains(uid)
    {
        return Error::new(Code::Conflict, "The object changed since it was shown.");
    }
    error
}

fn preconditions(uid: &str, version: &Option<String>) -> Value {
    let mut conditions = json!({"uid": uid});
    if let Some(version) = version {
        conditions["resourceVersion"] = version.as_str().into();
    }
    conditions
}

async fn scale(
    cluster: &Cluster,
    path: &str,
    uid: &str,
    version: Option<String>,
    replicas: u32,
) -> Result<Receipt, Error> {
    let path = format!("{path}/scale");
    let mut tries = 3;
    loop {
        let mut now = cluster.get(&path).await?;
        changed(uid, now["metadata"]["uid"].as_str())?;
        if let Some(version) = &version {
            changed(version, now["metadata"]["resourceVersion"].as_str())?;
        }
        now["spec"]["replicas"] = replicas.into();
        let body = now.to_string().into_bytes();
        let query = format!("{path}?fieldManager={MANAGER}");
        tries -= 1;
        match cluster.send(Method::PUT, &query, JSON, body).await {
            // Its status changed in between, which does not matter to a person that gave no version.
            Err(e) if e.code == Code::Conflict && version.is_none() && tries > 0 => {}
            answer => {
                let version = answer?["metadata"]["resourceVersion"]
                    .as_str()
                    .map(str::to_owned);
                return Ok(Receipt {
                    uid: uid.to_owned(),
                    resource_version: version,
                });
            }
        }
    }
}

#[derive(Debug, Clone, Deserialize, Serialize)]
#[serde(deny_unknown_fields)]
pub struct Check {
    pub verb: String,
    #[serde(default)]
    pub group: String,
    pub resource: String,
    #[serde(default)]
    pub subresource: String,
    /// Empty means every namespace.
    #[serde(default)]
    pub namespace: String,
    #[serde(default)]
    pub name: String,
}

/// Answers, in the same order, what the credential may do.
pub async fn access(cluster: &Cluster, checks: Vec<Check>) -> Result<Vec<bool>, Error> {
    if checks.len() > MAX_CHECKS {
        return Err(Error::invalid(format!(
            "At most {MAX_CHECKS} checks at once."
        )));
    }
    let ask = |check: Check| async move {
        let review = json!({
            "apiVersion": "authorization.k8s.io/v1", "kind": "SelfSubjectAccessReview",
            "spec": {"resourceAttributes": check},
        });
        let path = "/apis/authorization.k8s.io/v1/selfsubjectaccessreviews";
        let body = review.to_string().into_bytes();
        let answer = cluster.send(Method::POST, path, JSON, body).await?;
        Ok(answer["status"]["allowed"].as_bool().unwrap_or(false))
    };
    stream::iter(checks)
        .map(ask)
        .buffered(8)
        .try_collect()
        .await
}

/// What the pods and the nodes use now. Null when the cluster does not measure it.
#[derive(Debug, Serialize)]
pub struct Usage {
    pub nodes: Option<Vec<Value>>,
    pub pods: Option<Vec<Value>>,
}

pub async fn usage(session: Arc<Session>) -> Result<Usage, Error> {
    let read = async |plural: &str| {
        let path = format!("/apis/metrics.k8s.io/v1beta1/{plural}");
        match session.cluster().get(&path).await {
            Ok(list) => Ok(list["items"].as_array().cloned()),
            // No metrics server, or one that does not run, or no access to it.
            Err(e) if matches!(e.code, Code::NotFound | Code::Unreachable | Code::Forbidden) => {
                Ok(None)
            }
            Err(e) => Err(e),
        }
    };
    Ok(Usage {
        nodes: read("nodes").await?,
        pods: read("pods").await?,
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::cluster::tests::fake;
    use crate::watch::tests::fast;
    use axum::{
        Json, Router,
        extract::Request,
        http::StatusCode,
        response::{IntoResponse, Response},
    };
    use http_body_util::BodyExt;
    use std::collections::HashMap;
    use std::sync::Mutex;

    #[derive(Clone, Debug)]
    struct Sent {
        method: String,
        path: String,
        query: String,
        body: Value,
        content_type: String,
    }

    type Answer = Arc<dyn Fn(&Sent) -> Option<(u16, Value)> + Send + Sync>;

    /// Answers writes by the given function and records them. Reads come from a fixed set.
    struct Fake {
        session: Arc<Session>,
        sent: Arc<Mutex<Vec<Sent>>>,
    }

    fn entry(name: &str, kind: &str, namespaced: bool) -> Value {
        json!({"name": name, "kind": kind, "namespaced": namespaced, "verbs": ["get"]})
    }

    fn fixed(path: &str) -> Option<Value> {
        let list = |entries: Value| Some(json!({"resources": entries}));
        let group = |n: &str| json!({"name": n, "preferredVersion": {"version": "v1"}, "versions": [{"version": "v1"}]});
        match path {
            "/readyz" | "/version" => Some(json!({})),
            "/api" => Some(json!({"versions": ["v1"]})),
            "/apis" => Some(
                json!({"groups": [group("apps"), group("batch"), group("apiextensions.k8s.io")]}),
            ),
            "/api/v1" => list(json!([
                entry("pods", "Pod", true),
                entry("pods/resize", "Pod", true),
                entry("nodes", "Node", false),
                entry("secrets", "Secret", true),
                entry("configmaps", "ConfigMap", true),
                entry("namespaces", "Namespace", false),
            ])),
            "/apis/apps/v1" => list(json!([
                entry("deployments", "Deployment", true),
                entry("deployments/scale", "Scale", true),
                entry("daemonsets", "DaemonSet", true),
            ])),
            "/apis/batch/v1" => list(json!([
                entry("cronjobs", "CronJob", true),
                entry("jobs", "Job", true)
            ])),
            "/apis/apiextensions.k8s.io/v1" => list(json!([entry(
                "customresourcedefinitions",
                "CustomResourceDefinition",
                false
            )])),
            _ => None,
        }
    }

    fn api(
        objects: Value,
        answer: impl Fn(&Sent) -> Option<(u16, Value)> + Send + Sync + 'static,
    ) -> Fake {
        let objects: HashMap<String, Value> = serde_json::from_value(objects).unwrap();
        let (objects, answer): (_, Answer) = (Arc::new(objects), Arc::new(answer));
        let sent: Arc<Mutex<Vec<Sent>>> = Arc::default();
        let log = sent.clone();
        let handle = move |request: Request| {
            let (objects, answer, log) = (objects.clone(), answer.clone(), log.clone());
            async move {
                let (parts, body) = request.into_parts();
                let path = parts.uri.path().to_owned();
                let reply = |code: u16, value: Value| -> Response {
                    (StatusCode::from_u16(code).unwrap(), Json(value)).into_response()
                };
                if let Some(value) = fixed(&path).filter(|_| parts.method == Method::GET) {
                    return reply(200, value);
                }
                let bytes = body.collect().await.unwrap().to_bytes();
                let header = parts
                    .headers
                    .get("content-type")
                    .map(|v| v.to_str().unwrap().to_owned());
                let sent = Sent {
                    method: parts.method.to_string(),
                    path,
                    query: parts.uri.query().unwrap_or_default().to_owned(),
                    body: serde_json::from_slice(&bytes).unwrap_or(Value::Null),
                    content_type: header.unwrap_or_default(),
                };
                if parts.method == Method::GET {
                    if let Some((code, value)) = answer(&sent) {
                        return reply(code, value);
                    }
                    let found = objects.get(&sent.path).cloned();
                    return reply(
                        if found.is_some() { 200 } else { 404 },
                        found.unwrap_or_default(),
                    );
                }
                log.lock().unwrap().push(sent.clone());
                let (code, value) = answer(&sent).unwrap_or_else(|| {
                    let mut body = sent.body.clone();
                    if body.is_object() {
                        body["metadata"]["resourceVersion"] = "9".into();
                        body["metadata"]["uid"] = "u1".into();
                    }
                    (200, body)
                });
                reply(code, value)
            }
        };
        let cluster = fake(Router::new().fallback(handle));
        Fake {
            session: Arc::new(Session::start(cluster, fast()).unwrap()),
            sent,
        }
    }

    impl Fake {
        fn sent(&self) -> Vec<Sent> {
            self.sent.lock().unwrap().clone()
        }

        async fn apply(&self, manifests: Value, dry: bool) -> Vec<Applied> {
            let request = json!({"manifests": manifests});
            apply(&self.session, serde_json::from_value(request).unwrap(), dry)
                .await
                .unwrap()
        }

        async fn act(&self, api: &str, kind: &str, action: Value) -> Result<Receipt, Error> {
            self.act_on(api, kind, json!({"uid": "u1", "action": action}))
                .await
        }

        async fn act_on(
            &self,
            api: &str,
            kind: &str,
            mut request: Value,
        ) -> Result<Receipt, Error> {
            request["target"] =
                json!({"api_version": api, "kind": kind, "namespace": "n", "name": "a"});
            act(&self.session, serde_json::from_value(request).unwrap()).await
        }
    }

    fn none(_: &Sent) -> Option<(u16, Value)> {
        None
    }

    fn manifest(api: &str, kind: &str, name: &str) -> Value {
        json!({"apiVersion": api, "kind": kind, "metadata": {"name": name, "namespace": "n"}})
    }

    fn outcomes(results: &[Applied]) -> Vec<Outcome> {
        results.iter().map(|r| r.outcome).collect()
    }

    impl Fake {
        async fn replace(&self, change: Value, dry: bool) -> Result<Applied, Error> {
            let mut request = json!({"uid": "u1", "resource_version": "5",
                "target": {"api_version": "v1", "kind": "Secret", "namespace": "n", "name": "a"},
                "manifest": {"apiVersion": "v1", "kind": "Secret", "metadata": {"name": "a", "namespace": "n"}, "data": {"a": "(hidden)", "b": "bmV3"}}});
            for (key, value) in change.as_object().unwrap() {
                request[key] = value.clone();
            }
            replace(&self.session, serde_json::from_value(request).unwrap(), dry).await
        }
    }

    fn secret() -> Value {
        json!({"/api/v1/namespaces/n/secrets/a": {"apiVersion": "v1", "kind": "Secret", "status": {"s": 1}, "data": {"a": "b2xk", "b": "b2xk"},
            "metadata": {"name": "a", "namespace": "n", "uid": "u1", "resourceVersion": "5", "finalizers": ["f"], "ownerReferences": [{"uid": "o"}],
                "managedFields": [{}], "annotations": {"x": "y", LAST_APPLIED: "b2xk"}}}})
    }

    #[tokio::test]
    async fn gives_an_editor_the_object_without_the_values_of_a_secret() {
        let api = api(secret(), none);
        let request = json!({"editable": true, "contents": true, "target": {"api_version": "v1", "kind": "Secret", "namespace": "n", "name": "a"}});
        let object = read(&api.session, serde_json::from_value(request).unwrap())
            .await
            .unwrap();
        assert_eq!(object["data"], json!({"a": "(hidden)", "b": "(hidden)"}));
        assert_eq!(object["metadata"]["annotations"], json!({"x": "y"}));
        assert!(!object.to_string().contains("b2xk"));
    }

    #[tokio::test]
    async fn replaces_only_what_the_person_saw_and_keeps_what_they_cannot_see() {
        let api = api(secret(), none);
        let manifest = json!({"apiVersion": "v1", "kind": "Secret", "status": {"mine": 1}, "data": {"a": "(hidden)", "b": "bmV3"},
            "metadata": {"name": "a", "namespace": "n", "uid": "other", "ownerReferences": [], "finalizers": [], "annotations": {"x": "z"}}});
        for dry in [true, false] {
            let result = api
                .replace(json!({"manifest": manifest}), dry)
                .await
                .unwrap();
            assert_eq!(result.outcome, Outcome::Changed);
            assert_eq!(result.before.unwrap()["data"]["a"], "(hidden)");
            assert_eq!(result.after.unwrap()["data"]["b"], "(hidden, new)");
        }
        let sent = api.sent();
        assert_eq!(sent[0].query, "fieldManager=coolify&dryRun=All");
        assert_eq!(sent[1].query, "fieldManager=coolify");
        assert_eq!(
            (sent[1].method.as_str(), sent[1].content_type.as_str()),
            ("PUT", JSON)
        );
        let body = &sent[1].body;
        assert_eq!(body["data"], json!({"a": "b2xk", "b": "bmV3"}));
        assert_eq!(body["status"], json!({"s": 1}));
        assert_eq!(
            body["metadata"],
            json!({"name": "a", "namespace": "n", "uid": "u1", "resourceVersion": "5", "finalizers": ["f"],
                "ownerReferences": [{"uid": "o"}], "annotations": {"x": "z", LAST_APPLIED: "b2xk"}})
        );
    }

    #[tokio::test]
    async fn refuses_a_stale_edit() {
        let api = api(secret(), none);
        for (change, code) in [
            (json!({"uid": "u0"}), Code::Conflict),
            (json!({"resource_version": "4"}), Code::Conflict),
            (json!({"uid": ""}), Code::Invalid),
            (json!({"resource_version": ""}), Code::Invalid),
        ] {
            let error = api.replace(change, false).await.unwrap_err();
            assert_eq!(error.code, code);
        }
        assert!(api.sent().is_empty());
    }

    #[tokio::test]
    async fn an_edit_stays_the_same_object() {
        let api = api(secret(), none);
        let good = json!({"apiVersion": "v1", "kind": "Secret", "metadata": {"name": "a", "namespace": "n", "annotations": {}}});
        for (pointer, value) in [
            ("/kind", json!("ConfigMap")),
            ("/apiVersion", json!("v2")),
            ("/metadata/name", json!("b")),
            ("/metadata/namespace", json!("m")),
            ("/metadata/annotations", json!([])),
            ("/metadata/annotations", json!("x")),
        ] {
            let mut manifest = good.clone();
            *manifest.pointer_mut(pointer).unwrap() = value;
            let error = api
                .replace(json!({"manifest": manifest}), false)
                .await
                .unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{pointer}");
        }
        let mut manifest = good;
        manifest["data"] = json!({"c": "(hidden)"});
        let error = api
            .replace(json!({"manifest": manifest}), false)
            .await
            .unwrap_err();
        assert_eq!(error.message, "The value of c is not known. Write it.");
        assert!(api.sent().is_empty());
    }

    #[tokio::test]
    async fn applies_in_order_as_one_manager() {
        let api = api(json!({}), none);
        let results = api
            .apply(
                json!([
                    manifest("v1", "Namespace", "n"),
                    manifest("apps/v1", "Deployment", "a")
                ]),
                false,
            )
            .await;
        assert_eq!(outcomes(&results), [Outcome::Created, Outcome::Created]);
        let sent = api.sent();
        let paths: Vec<_> = sent.iter().map(|s| s.path.as_str()).collect();
        assert_eq!(
            paths,
            [
                "/api/v1/namespaces/n",
                "/apis/apps/v1/namespaces/n/deployments/a"
            ]
        );
        assert!(
            sent.iter()
                .all(|s| s.query == "fieldManager=coolify&force=false" && s.content_type == APPLY)
        );
        assert!(sent[0].body["metadata"].get("namespace").is_none());
        assert_eq!(results[1].uid.as_deref(), Some("u1"));
        assert_eq!(results[1].resource_version.as_deref(), Some("9"));
        assert!(results[1].after.is_none());
    }

    #[tokio::test]
    async fn does_not_send_what_only_the_api_server_writes() {
        let api = api(json!({}), none);
        let mut object = manifest("v1", "Pod", "a");
        for field in [
            "managedFields",
            "creationTimestamp",
            "generation",
            "selfLink",
        ] {
            object["metadata"][field] = json!("x");
        }
        api.apply(json!([object]), false).await;
        assert_eq!(api.sent()[0].body, manifest("v1", "Pod", "a"));
    }

    #[tokio::test]
    async fn tells_changed_from_unchanged() {
        let live = json!({"apiVersion": "v1", "kind": "ConfigMap", "status": {"x": 1}, "data": {"a": "1"},
            "metadata": {"name": "a", "namespace": "n", "uid": "u1", "resourceVersion": "5", "managedFields": []}});
        let api = api(json!({"/api/v1/namespaces/n/configmaps/a": live}), none);
        let mut same = manifest("v1", "ConfigMap", "a");
        same["data"] = json!({"a": "1"});
        let mut other = same.clone();
        other["data"]["a"] = "2".into();
        let results = api.apply(json!([same, other]), false).await;
        assert_eq!(outcomes(&results), [Outcome::Unchanged, Outcome::Changed]);
    }

    #[tokio::test]
    async fn stops_at_the_first_failure_and_names_the_conflicts() {
        let api = api(json!({}), |s| {
            s.path.ends_with("/a").then(|| (409, json!({"message": "owned", "details": {"causes": [
                {"reason": "FieldManagerConflict", "field": ".data.x", "message": "conflict with \"helm\""}]}})))
        });
        let all = json!([
            manifest("v1", "Pod", "b"),
            manifest("v1", "Pod", "a"),
            manifest("v1", "Pod", "c")
        ]);
        let results = api.apply(all.clone(), false).await;
        assert_eq!(
            outcomes(&results),
            [Outcome::Created, Outcome::Failed, Outcome::Skipped]
        );
        assert_eq!(results[1].code, Some(Code::Conflict));
        assert_eq!(results[1].conflicts[0].field, ".data.x");
        let results = api.apply(all, true).await;
        assert_eq!(
            outcomes(&results),
            [Outcome::Created, Outcome::Failed, Outcome::Created]
        );
    }

    #[tokio::test]
    async fn a_dry_run_changes_nothing_and_shows_both_sides() {
        let api = api(json!({}), none);
        let results = api.apply(json!([manifest("v1", "Pod", "a")]), true).await;
        assert!(api.sent().iter().all(|s| s.query.ends_with("&dryRun=All")));
        assert!(results[0].before.is_none());
        assert_eq!(results[0].after.as_ref().unwrap()["metadata"]["name"], "a");
    }

    #[tokio::test]
    async fn a_dry_run_shows_which_secrets_differ_and_no_secret() {
        let live = json!({"metadata": {"name": "a", "uid": "u1", "annotations": {
            "kubectl.kubernetes.io/last-applied-configuration": "c2FtZQ"}},
            "data": {"same": "c2FtZQ", "other": "b2xk", "gone": "Z29uZQ"}});
        let api = api(json!({"/api/v1/namespaces/n/secrets/a": live}), none);
        let mut secret = manifest("v1", "Secret", "a");
        secret["data"] = json!({"same": "c2FtZQ", "other": "bmV3", "added": "YWRkZWQ"});
        secret["stringData"] = json!({"plain": "visible"});
        let result = api.apply(json!([secret]), true).await.remove(0);
        let (before, after) = (result.before.unwrap(), result.after.unwrap());
        assert_eq!(
            before["data"],
            json!({"same": "(hidden)", "other": "(hidden)", "gone": "(hidden)"})
        );
        assert_eq!(
            after["data"],
            json!({"same": "(hidden)", "other": "(hidden, new)", "added": "(hidden, new)"})
        );
        let text = format!("{before}{after}");
        for value in ["c2FtZQ", "b2xk", "Z29uZQ", "bmV3", "YWRkZWQ", "visible"] {
            assert!(!text.contains(value), "{value}");
        }
    }

    #[tokio::test]
    async fn a_dry_run_cannot_check_what_needs_the_rest_of_the_set() {
        let api = api(json!({}), |s| {
            s.path
                .contains("/namespaces/n/")
                .then(|| (404, json!({"message": "namespaces \"n\" not found"})))
        });
        let mut crd = manifest(
            "apiextensions.k8s.io/v1",
            "CustomResourceDefinition",
            "things.example.com",
        );
        crd["spec"] = json!({"group": "example.com", "names": {"kind": "Thing"}, "versions": [{"name": "v1"}]});
        let all = json!([
            manifest("v1", "Pod", "a"),
            manifest("v1", "Namespace", "n"),
            crd,
            manifest("v1", "Pod", "a"),
            manifest("example.com/v1", "Thing", "t"),
            manifest("example.com/v1", "Other", "t")
        ]);
        let results = api.apply(all, true).await;
        use Outcome::*;
        assert_eq!(
            outcomes(&results),
            [Failed, Created, Created, Unchecked, Unchecked, Failed]
        );
        assert_eq!(results[5].code, Some(Code::NotFound));
    }

    #[tokio::test]
    async fn refuses_manifests_that_have_no_place() {
        let api = api(json!({}), none);
        for object in [
            json!({}),
            json!({"kind": "Pod"}),
            json!("x"),
            json!(null),
            json!({"apiVersion": "v1", "kind": "Pod", "metadata": {"generateName": "a-"}}),
        ] {
            let request = Apply {
                manifests: vec![manifest("v1", "Pod", "ok"), object],
                force: false,
            };
            assert_eq!(
                apply(&api.session, request, false).await.unwrap_err().code,
                Code::Invalid
            );
        }
        for bad in ["../x", "a/b", "..", "a%2fb"] {
            let result = api
                .apply(json!([manifest("v1", "Pod", bad)]), false)
                .await
                .remove(0);
            assert_eq!(result.code, Some(Code::Invalid), "{bad}");
        }
        let result = api
            .apply(
                json!([{"apiVersion": "v1", "kind": "Pod", "metadata": {"name": "a"}}]),
                false,
            )
            .await;
        assert_eq!(result[0].code, Some(Code::Invalid));
        assert!(api.sent().is_empty());
        let request = Apply {
            manifests: vec![manifest("v1", "Pod", "a"); MAX_MANIFESTS + 1],
            force: false,
        };
        assert!(apply(&api.session, request, false).await.is_err());
    }

    #[tokio::test]
    async fn takes_fields_of_others_only_when_told() {
        let api = api(json!({}), none);
        let request = Apply {
            manifests: vec![manifest("v1", "Pod", "a")],
            force: true,
        };
        apply(&api.session, request, false).await.unwrap();
        assert!(api.sent()[0].query.contains("force=true"));
    }

    #[tokio::test]
    async fn restarts_workloads_like_kubectl() {
        let api = api(json!({}), none);
        for kind in ["Deployment", "DaemonSet"] {
            let receipt = api
                .act("apps/v1", kind, json!({"type": "restart"}))
                .await
                .unwrap();
            assert_eq!(receipt.resource_version.as_deref(), Some("9"));
        }
        let sent = api.sent().remove(0);
        assert_eq!(
            (sent.method.as_str(), sent.content_type.as_str()),
            ("PATCH", MERGE)
        );
        assert_eq!(sent.body["metadata"], json!({"uid": "u1"}));
        let stamp = &sent.body["spec"]["template"]["metadata"]["annotations"]["kubectl.kubernetes.io/restartedAt"];
        assert!(stamp.as_str().unwrap().ends_with('Z'), "{stamp}");
    }

    #[tokio::test]
    async fn pauses_and_resumes() {
        let api = api(json!({}), none);
        for (version, kind, action, spec) in [
            ("apps/v1", "Deployment", "pause", json!({"paused": true})),
            ("apps/v1", "Deployment", "resume", json!({"paused": false})),
            ("batch/v1", "CronJob", "pause", json!({"suspend": true})),
            ("batch/v1", "Job", "resume", json!({"suspend": false})),
            ("v1", "Node", "cordon", json!({"unschedulable": true})),
            ("v1", "Node", "uncordon", json!({"unschedulable": false})),
        ] {
            api.act(version, kind, json!({"type": action}))
                .await
                .unwrap();
            assert_eq!(
                api.sent().pop().unwrap().body["spec"],
                spec,
                "{kind} {action}"
            );
        }
    }

    #[tokio::test]
    async fn refuses_an_action_that_the_kind_does_not_have() {
        let api = api(json!({}), none);
        for (version, kind, action) in [
            ("v1", "Pod", json!({"type": "restart"})),
            ("v1", "Pod", json!({"type": "scale", "replicas": 2})),
            ("apps/v1", "DaemonSet", json!({"type": "pause"})),
            ("apps/v1", "Deployment", json!({"type": "evict"})),
            ("apps/v1", "Deployment", json!({"type": "cordon"})),
        ] {
            let code = api.act(version, kind, action).await.unwrap_err().code;
            assert_eq!(code, Code::Invalid);
        }
        assert!(api.sent().is_empty());
    }

    #[test]
    fn knows_only_its_own_actions() {
        for action in [
            json!({"type": "exec"}),
            json!({"type": "scale"}),
            json!({"type": "scale", "replicas": -1}),
            json!({"type": "delete", "x": 1}),
            json!({"type": "label"}),
            json!({"type": "label", "labels": {"a": 1}}),
            json!({"type": "label", "labels": {"a": "b"}, "x": 1}),
            json!({"type": "debug", "name": "a", "image": "b"}),
            json!({"type": "debug", "name": "a", "image": "b", "target": "c", "tty": true}),
            json!("restart"),
        ] {
            assert!(
                serde_json::from_value::<Action>(action.clone()).is_err(),
                "{action}"
            );
        }
    }

    #[tokio::test]
    async fn labels_any_kind_only_as_the_object_that_was_shown() {
        let api = api(json!({}), none);
        let labels = json!({"app": "web", "example.com/tier": "", "old": null});
        for (version, kind) in [("v1", "Pod"), ("apps/v1", "Deployment"), ("v1", "Node")] {
            let action = json!({"type": "label", "labels": labels});
            let receipt = api.act(version, kind, action).await.unwrap();
            assert_eq!(
                (receipt.uid.as_str(), receipt.resource_version.as_deref()),
                ("u1", Some("9"))
            );
            let sent = api.sent().pop().unwrap();
            assert_eq!(
                (
                    sent.method.as_str(),
                    sent.content_type.as_str(),
                    sent.query.as_str()
                ),
                ("PATCH", MERGE, "fieldManager=coolify")
            );
            assert_eq!(sent.body["metadata"]["labels"], labels, "{kind}");
            assert_eq!(sent.body["metadata"]["uid"], "u1");
            assert!(sent.body["metadata"].get("resourceVersion").is_none());
        }
        let versioned = json!({"uid": "u1", "resource_version": "7", "action": {"type": "label", "labels": {"a": "b"}}});
        api.act_on("v1", "Pod", versioned).await.unwrap();
        let sent = api.sent().pop().unwrap();
        assert_eq!(sent.body["metadata"]["resourceVersion"], "7");
        assert_eq!(sent.body.as_object().unwrap().len(), 1);
    }

    #[tokio::test]
    async fn refuses_labels_that_kubernetes_would_refuse() {
        let api = api(json!({}), none);
        let many = |n: usize| {
            let all = (0..n).map(|i| (format!("k{i}"), json!("v")));
            Value::Object(all.collect())
        };
        let long = "x".repeat(64);
        let long_prefix = format!("{}.com/a", vec!["a".repeat(60); 5].join("."));
        let mut bad = vec![json!({}), many(MAX_LABELS + 1)];
        let keys = [
            "",
            " a",
            "a b",
            "-a",
            "a-",
            "a/b/c",
            "/a",
            "Up.com/a",
            "a_b.com/a",
            "a..b/c",
            "ü",
        ];
        for key in keys
            .into_iter()
            .chain([long.as_str(), long_prefix.as_str()])
        {
            bad.push(json!({key: "v"}));
        }
        for value in ["-v", "v-", "a b", "ü", long.as_str()] {
            bad.push(json!({"k": value}));
        }
        for labels in bad {
            let action = json!({"type": "label", "labels": labels});
            let error = api.act("v1", "Pod", action).await.unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{labels}");
        }
        assert!(api.sent().is_empty());
        let edge = json!({"a.b-c/Z_9.x": "0", "k": "x".repeat(63)});
        for labels in [many(MAX_LABELS), edge] {
            let action = json!({"type": "label", "labels": labels});
            api.act("v1", "Pod", action).await.unwrap();
        }
    }

    const POD: &str = "/api/v1/namespaces/n/pods/a";

    fn pod(container: Value, status: Value) -> Value {
        json!({POD: {"metadata": {"uid": "u1"}, "spec": {"containers": [{"name": "side"}, container]}, "status": status}})
    }

    async fn identity_of(objects: Value) -> Value {
        let api = api(objects, none);
        api.act("v1", "Pod", debug(json!({}))).await.unwrap();
        let sent = api.sent().remove(0);
        sent.body["spec"]["ephemeralContainers"][0]["securityContext"].clone()
    }

    #[tokio::test]
    async fn a_debug_container_is_who_the_target_is_and_not_more() {
        let restricted = json!({
            "runAsUser": 5, "runAsGroup": 6, "runAsNonRoot": true, "seccompProfile": {"type": "RuntimeDefault"},
            "capabilities": {"drop": ["ALL"], "add": ["NET_BIND_SERVICE"]},
        });
        let mut expected = restricted.clone();
        expected["allowPrivilegeEscalation"] = false.into();
        let web = |context: &Value| json!({"name": "web", "securityContext": context});
        assert_eq!(
            identity_of(pod(web(&restricted), json!({}))).await,
            expected
        );
        // What the kubelet saw is right: an image can have its own user.
        let seen = json!({"containerStatuses": [
            {"name": "side", "user": {"linux": {"uid": 1, "gid": 1}}},
            {"name": "web", "user": {"linux": {"uid": 0, "gid": 7}}},
        ]});
        expected["runAsUser"] = 0.into();
        expected["runAsGroup"] = 7.into();
        assert_eq!(identity_of(pod(web(&restricted), seen)).await, expected);
        let privileged = json!({"privileged": true, "allowPrivilegeEscalation": true, "procMount": "Unmasked", "readOnlyRootFilesystem": true, "capabilities": {"add": ["SYS_ADMIN"]}});
        let least = json!({"allowPrivilegeEscalation": false, "capabilities": {"drop": ["ALL"]}});
        assert_eq!(identity_of(pod(web(&privileged), json!({}))).await, least);
        let sidecar = json!({POD: {"metadata": {"uid": "u1"},
            "spec": {"containers": [], "initContainers": [web(&json!({"runAsUser": 8}))]},
            "status": {"initContainerStatuses": [{"name": "web", "user": {"linux": {"uid": 9, "gid": 9}}}]}}});
        let nine = json!({"allowPrivilegeEscalation": false, "runAsUser": 9, "runAsGroup": 9});
        assert_eq!(identity_of(sidecar).await, nine);
    }

    #[tokio::test]
    async fn refuses_a_debug_container_for_another_pod_or_container() {
        let mut other = pod(json!({"name": "web"}), json!({}));
        other[POD]["metadata"]["uid"] = "u2".into();
        let missing = pod(json!({"name": "db"}), json!({}));
        for (objects, code) in [
            (other, Code::Conflict),
            (missing, Code::Invalid),
            (json!({}), Code::NotFound),
        ] {
            let api = api(objects, none);
            let error = api.act("v1", "Pod", debug(json!({}))).await.unwrap_err();
            assert_eq!(error.code, code);
            assert!(api.sent().is_empty());
        }
    }

    fn debug(change: Value) -> Value {
        let mut action =
            json!({"type": "debug", "name": "debug-1", "image": "busybox:1.37", "target": "web"});
        for (key, new) in change.as_object().unwrap() {
            action[key] = new.clone();
        }
        action
    }

    #[tokio::test]
    async fn adds_a_debug_container_to_the_pod_that_was_shown() {
        let api = api(pod(json!({"name": "web"}), json!({})), none);
        let request = json!({"uid": "u1", "resource_version": "7", "action": debug(json!({}))});
        let receipt = api.act_on("v1", "Pod", request).await.unwrap();
        assert_eq!(receipt.resource_version.as_deref(), Some("9"));
        let sent = api.sent().remove(0);
        assert_eq!(sent.path, "/api/v1/namespaces/n/pods/a/ephemeralcontainers");
        assert_eq!(
            (
                sent.method.as_str(),
                sent.content_type.as_str(),
                sent.query.as_str()
            ),
            ("PATCH", STRATEGIC, "fieldManager=coolify")
        );
        let expected = json!({
            "metadata": {"uid": "u1", "resourceVersion": "7"},
            "spec": {"ephemeralContainers": [{
                "name": "debug-1", "image": "busybox:1.37", "targetContainerName": "web",
                "command": ["sh", "-c", "sleep 28800"],
                "securityContext": {"allowPrivilegeEscalation": false},
            }]},
        });
        assert_eq!(sent.body, expected);
    }

    #[tokio::test]
    async fn refuses_a_debug_container_that_is_not_valid_or_has_no_pod() {
        let api = api(pod(json!({"name": "web"}), json!({})), none);
        let bad = [
            json!({"name": ""}),
            json!({"name": "Debug"}),
            json!({"name": "a_b"}),
            json!({"name": "a.b"}),
            json!({"name": "-a"}),
            json!({"name": "a-"}),
            json!({"name": "n".repeat(64)}),
            json!({"target": ""}),
            json!({"target": "Web"}),
            json!({"image": ""}),
            json!({"image": "a b"}),
            json!({"image": "a\tb"}),
            json!({"image": "i".repeat(MAX_IMAGE + 1)}),
        ];
        for change in bad {
            let action = debug(change.clone());
            let error = api.act("v1", "Pod", action).await.unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{change}");
        }
        for (version, kind) in [("apps/v1", "Deployment"), ("v1", "Node"), ("v1", "Secret")] {
            let error = api.act(version, kind, debug(json!({}))).await.unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{kind}");
        }
        assert!(api.sent().is_empty());
        let edge = json!({"image": "i".repeat(MAX_IMAGE), "name": "n".repeat(63)});
        api.act("v1", "Pod", debug(edge)).await.unwrap();
    }

    #[tokio::test]
    async fn another_uid_stops_a_label_and_a_debug_container() {
        let api = api(pod(json!({"name": "web"}), json!({})), |s| {
            (s.method == "PATCH").then(|| {
                (
                    422,
                    json!({"message": "metadata.uid: Invalid value: \"u1\": field is immutable"}),
                )
            })
        });
        let label = json!({"type": "label", "labels": {"a": "b"}});
        for action in [label, debug(json!({}))] {
            let error = api.act("v1", "Pod", action).await.unwrap_err();
            assert_eq!(error.code, Code::Conflict);
        }
    }

    #[tokio::test]
    async fn resizes_the_pod_that_was_shown() {
        let api = api(json!({}), none);
        let action = json!({"type": "resize", "container": "web",
            "requests": {"cpu": "250m", "memory": "1.5Gi"}, "limits": {"cpu": null}});
        api.act("v1", "Pod", action).await.unwrap();
        let sent = api.sent().remove(0);
        assert_eq!(sent.method, "PATCH");
        assert_eq!(sent.path, "/api/v1/namespaces/n/pods/a/resize");
        assert_eq!(sent.body["metadata"]["uid"], "u1");
        let expected = json!({"containers": [{"name": "web", "resources": {
            "requests": {"cpu": "250m", "memory": "1.5Gi"}, "limits": {"cpu": null},
        }}]});
        assert_eq!(sent.body["spec"], expected);
    }

    #[tokio::test]
    async fn refuses_a_resize_that_is_not_valid_or_has_no_pod() {
        let api = api(json!({}), none);
        let bad = [
            json!({"type": "resize", "container": "web"}),
            json!({"type": "resize", "container": "We b", "limits": {"cpu": "1"}}),
            json!({"type": "resize", "container": "web", "limits": {"nvidia.com/gpu": "1"}}),
            json!({"type": "resize", "container": "web", "limits": {"cpu": ""}}),
            json!({"type": "resize", "container": "web", "limits": {"cpu": "-1"}}),
            json!({"type": "resize", "container": "web", "requests": {"cpu": "1"}, "limits": {"memory": "1 Gi"}}),
            json!({"type": "resize", "container": "web", "limits": {"memory": "1".repeat(33)}}),
        ];
        for action in bad {
            let error = api.act("v1", "Pod", action.clone()).await.unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{action}");
        }
        let good = json!({"type": "resize", "container": "web", "limits": {"cpu": "1"}});
        let error = api.act("apps/v1", "Deployment", good).await.unwrap_err();
        assert_eq!(error.code, Code::Invalid);
        assert!(api.sent().is_empty());
    }

    fn scale_of(uid: &str, version: &str) -> Value {
        json!({"/apis/apps/v1/namespaces/n/deployments/a/scale": {"kind": "Scale",
            "metadata": {"uid": uid, "resourceVersion": version}, "spec": {"replicas": 1}}})
    }

    #[tokio::test]
    async fn scales_the_object_that_was_shown() {
        let fake = api(scale_of("u1", "5"), none);
        fake.act(
            "apps/v1",
            "Deployment",
            json!({"type": "scale", "replicas": 0}),
        )
        .await
        .unwrap();
        let sent = fake.sent().remove(0);
        assert_eq!(
            (sent.method.as_str(), &sent.body["spec"]["replicas"]),
            ("PUT", &json!(0))
        );
        assert_eq!(sent.body["metadata"]["resourceVersion"], "5");

        let other = api(scale_of("another", "5"), none);
        let error = other
            .act(
                "apps/v1",
                "Deployment",
                json!({"type": "scale", "replicas": 2}),
            )
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Conflict);
        let newer = json!({"uid": "u1", "resource_version": "4", "action": {"type": "scale", "replicas": 2}});
        assert_eq!(
            fake.act_on("apps/v1", "Deployment", newer)
                .await
                .unwrap_err()
                .code,
            Code::Conflict
        );
        assert!(other.sent().is_empty());
    }

    #[tokio::test]
    async fn tries_a_scale_again_when_only_the_status_changed() {
        let fake = api(scale_of("u1", "5"), |s| {
            (s.method == "PUT").then(|| (409, json!({"message": "changed"})))
        });
        let error = fake
            .act(
                "apps/v1",
                "Deployment",
                json!({"type": "scale", "replicas": 2}),
            )
            .await
            .unwrap_err();
        assert_eq!((error.code, fake.sent().len()), (Code::Conflict, 3));
        let exact = json!({"uid": "u1", "resource_version": "5", "action": {"type": "scale", "replicas": 2}});
        fake.act_on("apps/v1", "Deployment", exact)
            .await
            .unwrap_err();
        assert_eq!(fake.sent().len(), 4);
    }

    #[tokio::test]
    async fn deletes_and_evicts_only_the_object_that_was_shown() {
        let api = api(json!({}), none);
        let request = json!({"uid": "u1", "resource_version": "7", "action": {"type": "delete", "grace_seconds": 0, "orphan": true}});
        api.act_on("v1", "Pod", request).await.unwrap();
        api.act("v1", "Pod", json!({"type": "delete"}))
            .await
            .unwrap();
        api.act("v1", "Pod", json!({"type": "evict"}))
            .await
            .unwrap();
        let sent = api.sent();
        assert_eq!(sent[0].method, "DELETE");
        assert_eq!(
            sent[0].body["preconditions"],
            json!({"uid": "u1", "resourceVersion": "7"})
        );
        assert_eq!(sent[0].body["gracePeriodSeconds"], 0);
        assert_eq!(sent[0].body["propagationPolicy"], "Orphan");
        assert_eq!(sent[1].body["propagationPolicy"], "Background");
        assert!(sent[1].body.get("gracePeriodSeconds").is_none());
        assert_eq!(sent[2].path, "/api/v1/namespaces/n/pods/a/eviction");
        assert_eq!(
            sent[2].body["deleteOptions"]["preconditions"],
            json!({"uid": "u1"})
        );
        let no_uid = json!({"uid": "", "action": {"type": "delete"}});
        assert_eq!(
            api.act_on("v1", "Pod", no_uid).await.unwrap_err().code,
            Code::Invalid
        );
    }

    #[tokio::test]
    async fn a_disruption_budget_refuses_an_eviction() {
        let api = api(json!({}), |s| {
            s.path
                .ends_with("eviction")
                .then(|| (429, json!({"message": "budget"})))
        });
        assert_eq!(
            api.act("v1", "Pod", json!({"type": "evict"}))
                .await
                .unwrap_err()
                .code,
            Code::Busy
        );
    }

    #[tokio::test]
    async fn another_uid_is_a_conflict() {
        let api = api(json!({}), |s| {
            (s.method == "PATCH").then(|| {
                (
                    422,
                    json!({"message": "metadata.uid: Invalid value: \"u1\": field is immutable"}),
                )
            })
        });
        let error = api
            .act("apps/v1", "Deployment", json!({"type": "restart"}))
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Conflict);
    }

    #[tokio::test]
    async fn shows_the_contents_of_a_secret_only_when_told() {
        let secret =
            json!({"metadata": {"name": "a", "managedFields": [1]}, "data": {"k": "hidden"}});
        let api = api(json!({"/api/v1/namespaces/n/secrets/a": secret}), none);
        let request = |contents| Read {
            contents,
            editable: false,
            target: Target {
                api_version: "v1".into(),
                kind: "Secret".into(),
                namespace: Some("n".into()),
                name: "a".into(),
            },
        };
        assert!(
            read(&api.session, request(false))
                .await
                .unwrap()
                .get("data")
                .is_none()
        );
        let full = read(&api.session, request(true)).await.unwrap();
        assert_eq!(
            full,
            json!({"metadata": {"name": "a"}, "data": {"k": "hidden"}})
        );
    }

    #[tokio::test]
    async fn answers_what_the_credential_may_do_in_order() {
        let api = api(json!({}), |s| {
            let allowed = s.body["spec"]["resourceAttributes"]["verb"] == "get";
            Some((201, json!({"status": {"allowed": allowed}})))
        });
        let check = |verb: &str| {
            serde_json::from_value(json!({"verb": verb, "resource": "pods", "namespace": "n"}))
                .unwrap()
        };
        let answers = access(
            api.session.cluster(),
            vec![check("get"), check("delete"), check("get")],
        )
        .await
        .unwrap();
        assert_eq!(answers, [true, false, true]);
        assert_eq!(
            api.sent()[0].body["spec"]["resourceAttributes"]["namespace"],
            "n"
        );
        assert!(
            access(api.session.cluster(), vec![check("get"); MAX_CHECKS + 1])
                .await
                .is_err()
        );
    }

    #[tokio::test]
    async fn a_failed_question_is_no_answer() {
        let api = api(json!({}), |_| Some((500, json!({}))));
        let check = serde_json::from_value(json!({"verb": "get", "resource": "pods"})).unwrap();
        assert!(access(api.session.cluster(), vec![check]).await.is_err());
    }

    #[tokio::test]
    async fn a_cluster_without_metrics_has_no_usage() {
        let without = api(json!({}), none);
        let usage_of = async |f: &Fake| usage(f.session.clone()).await.unwrap();
        assert!(usage_of(&without).await.nodes.is_none());
        let with = api(
            json!({"/apis/metrics.k8s.io/v1beta1/nodes": {"items": [1]}, "/apis/metrics.k8s.io/v1beta1/pods": {"items": []}}),
            none,
        );
        let found = usage_of(&with).await;
        assert_eq!(
            (found.nodes.unwrap().len(), found.pods.unwrap().len()),
            (1, 0)
        );
    }
}
