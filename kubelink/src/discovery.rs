//! What an API server offers. A broken part does not hide the rest.

use std::collections::{BTreeMap, HashSet};

use futures::{StreamExt, stream};
use serde::Serialize;
use serde_json::Value;

use crate::cluster::Cluster;
use crate::error::{Code, Error};
use crate::store::Resource;

#[derive(Debug, Serialize)]
pub struct Discovery {
    pub version: String,
    pub platform: String,
    /// The uid of the kube-system Namespace, which stays the same for the life of a cluster. Null when it cannot be read.
    pub uid: Option<String>,
    pub resources: Vec<Offer>,
    /// Group versions that did not answer, such as the API of a stopped metrics server, with the reason.
    pub failed: BTreeMap<String, String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Offer {
    #[serde(flatten)]
    pub resource: Resource,
    pub verbs: Vec<String>,
    pub subresources: Vec<String>,
    /// False when the group offers the same resource in a version that it prefers.
    pub preferred: bool,
}

impl Discovery {
    /// The resources to watch: each once, and none that only repeats others.
    pub fn watched(&self) -> Vec<Resource> {
        self.resources
            .iter()
            .filter(|offer| {
                let can = |verb| offer.verbs.iter().any(|v| v == verb);
                offer.preferred && can("list") && can("watch")
            })
            .map(|offer| offer.resource.clone())
            // Leases change every few seconds and tell nothing. Events are in the core group too.
            .filter(|r| r.group != "coordination.k8s.io")
            .filter(|r| (r.group.as_str(), r.plural.as_str()) != ("events.k8s.io", "events"))
            .collect()
    }

    /// True when the group version exists but did not answer, so its objects are not known to be gone.
    pub fn is_unknown(&self, resource: &Resource) -> bool {
        self.failed.contains_key(&resource.api_version())
    }
}

pub async fn discover(cluster: &Cluster) -> Result<Discovery, Error> {
    let version = cluster.get("/version").await?;
    let (core, groups) = futures::try_join!(cluster.get("/api"), cluster.get("/apis"))?;

    // In order: the core versions, then each group with its preferred version first.
    let mut versions: Vec<(String, String)> = texts(&core["versions"])
        .map(|v| (String::new(), v))
        .collect();
    for group in list(&groups["groups"]) {
        let preferred = text(&group["preferredVersion"]["version"]);
        let mut names: Vec<String> = list(&group["versions"])
            .map(|v| text(&v["version"]))
            .collect();
        names.sort_by_key(|v| *v != preferred);
        versions.extend(names.into_iter().map(|v| (text(&group["name"]), v)));
    }
    versions.retain(|(group, version)| (group.is_empty() || safe(group)) && safe(version));

    let read = |(group, version): (String, String)| async move {
        let path = match group.as_str() {
            "" => format!("/api/{version}"),
            group => format!("/apis/{group}/{version}"),
        };
        let answer = cluster.get(&path).await;
        (group, version, answer)
    };
    let answers: Vec<_> = stream::iter(versions).map(read).buffered(8).collect().await;

    let (mut resources, mut failed, mut known) = (Vec::new(), BTreeMap::new(), HashSet::new());
    for (group, version, answer) in answers {
        match answer {
            Ok(list) => resources.extend(offers(&group, &version, &list).map(|mut offer| {
                offer.preferred = known.insert((group.clone(), offer.resource.plural.clone()));
                offer
            })),
            Err(e) if e.code == Code::BadCredential => return Err(e),
            Err(e) => {
                let name = format!("{group}/{version}");
                failed.insert(name.trim_start_matches('/').to_owned(), e.message);
            }
        }
    }
    let system = cluster.get("/api/v1/namespaces/kube-system").await.ok();
    Ok(Discovery {
        version: text(&version["gitVersion"]),
        platform: text(&version["platform"]),
        uid: system
            .map(|n| text(&n["metadata"]["uid"]))
            .filter(|u| !u.is_empty()),
        resources,
        failed,
    })
}

fn offers(group: &str, version: &str, answer: &Value) -> impl Iterator<Item = Offer> {
    list(&answer["resources"])
        .filter(|entry| safe(&text(&entry["name"])))
        .map(move |entry| {
            let plural = text(&entry["name"]);
            let prefix = format!("{plural}/");
            let subresource = |other: &Value| {
                text(&other["name"])
                    .strip_prefix(&prefix)
                    .map(str::to_owned)
            };
            Offer {
                verbs: texts(&entry["verbs"]).collect(),
                subresources: list(&answer["resources"]).filter_map(subresource).collect(),
                preferred: false,
                resource: Resource {
                    group: group.to_owned(),
                    version: version.to_owned(),
                    kind: text(&entry["kind"]),
                    namespaced: entry["namespaced"].as_bool().unwrap_or(false),
                    plural,
                },
            }
        })
}

/// A name that becomes part of a URL.
pub fn safe(name: &str) -> bool {
    !name.is_empty()
        && !name.starts_with('.')
        && name
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'.')
}

fn list(value: &Value) -> impl Iterator<Item = &Value> {
    value.as_array().into_iter().flatten()
}

fn text(value: &Value) -> String {
    value.as_str().unwrap_or_default().to_owned()
}

fn texts(value: &Value) -> impl Iterator<Item = String> {
    list(value).filter_map(Value::as_str).map(str::to_owned)
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::cluster::tests::fake;
    use axum::{
        Json, Router,
        http::StatusCode,
        routing::{MethodRouter, get},
    };
    use serde_json::json;

    pub fn offer(name: &str, namespaced: bool) -> Value {
        json!({"name": name, "kind": "Thing", "namespaced": namespaced, "verbs": ["get", "list", "watch"]})
    }

    pub fn answer(value: Value) -> MethodRouter {
        get(move || async move { Json(value) })
    }

    fn group(name: &str, preferred: &str, versions: &[&str]) -> Value {
        let versions: Vec<_> = versions.iter().map(|v| json!({"version": v})).collect();
        json!({"name": name, "preferredVersion": {"version": preferred}, "versions": versions})
    }

    fn resources(offers: Value) -> MethodRouter {
        answer(json!({"resources": offers}))
    }

    fn api() -> Router {
        let core = json!([
            offer("pods", true),
            {"name": "pods/log", "kind": "Pod", "verbs": ["get"]},
            offer("nodes", false),
            {"name": "bindings", "kind": "Binding", "namespaced": true, "verbs": ["create"]},
            offer("../x", true),
        ]);
        let groups = json!({"groups": [
            group("autoscaling", "v2", &["v1", "v2"]),
            group("coordination.k8s.io", "v1", &["v1"]),
            group("events.k8s.io", "v1", &["v1"]),
            group("metrics.k8s.io", "v1beta1", &["v1beta1"]),
            group("../escape", "v1", &["v1"]),
        ]});
        let version = json!({"gitVersion": "v1.37.2+k3s1", "platform": "linux/amd64"});
        Router::new()
            .route("/version", answer(version))
            .route("/api", answer(json!({"versions": ["v1"]})))
            .route("/apis", answer(groups))
            .route("/api/v1", resources(core))
            .route(
                "/apis/autoscaling/v2",
                resources(json!([offer("scalers", true)])),
            )
            .route(
                "/apis/autoscaling/v1",
                resources(json!([offer("scalers", true), offer("olds", true)])),
            )
            .route(
                "/apis/coordination.k8s.io/v1",
                resources(json!([offer("leases", true)])),
            )
            .route(
                "/apis/events.k8s.io/v1",
                resources(json!([offer("events", true)])),
            )
            .route(
                "/apis/metrics.k8s.io/v1beta1",
                get(|| async { (StatusCode::SERVICE_UNAVAILABLE, "stopped") }),
            )
            .route(
                "/api/v1/namespaces/kube-system",
                answer(json!({"metadata": {"uid": "cluster-uid"}})),
            )
    }

    #[tokio::test]
    async fn finds_every_resource_and_names_what_failed() {
        let found = discover(&fake(api())).await.unwrap();
        assert_eq!(found.version, "v1.37.2+k3s1");
        assert_eq!(found.platform, "linux/amd64");
        assert_eq!(found.uid.as_deref(), Some("cluster-uid"));
        let failed = [("metrics.k8s.io/v1beta1".into(), "HTTP 503 stopped".into())];
        assert_eq!(found.failed, BTreeMap::from(failed));
        let names: Vec<_> = found
            .resources
            .iter()
            .map(|o| o.resource.plural.as_str())
            .collect();
        assert_eq!(
            names,
            [
                "pods", "nodes", "bindings", "scalers", "scalers", "olds", "leases", "events"
            ]
        );
        assert_eq!(found.resources[0].subresources, ["log"]);
    }

    #[tokio::test]
    async fn watches_each_resource_once_in_the_version_that_its_group_prefers() {
        let found = discover(&fake(api())).await.unwrap();
        let names: Vec<_> = found
            .watched()
            .iter()
            .map(|r| format!("{} {}", r.api_version(), r.plural))
            .collect();
        assert_eq!(
            names,
            [
                "v1 pods",
                "v1 nodes",
                "autoscaling/v2 scalers",
                "autoscaling/v1 olds"
            ]
        );
    }

    #[tokio::test]
    async fn an_api_that_does_not_answer_is_unknown_and_not_gone() {
        let found = discover(&fake(api())).await.unwrap();
        let resource = |group: &str, version: &str| Resource {
            group: group.into(),
            version: version.into(),
            ..crate::store::tests::pods()
        };
        assert!(found.is_unknown(&resource("metrics.k8s.io", "v1beta1")));
        assert!(!found.is_unknown(&resource("removed.example.com", "v1")));
    }

    #[tokio::test]
    async fn a_credential_that_may_not_read_kube_system_still_discovers() {
        let limited = Router::new()
            .route(
                "/api/v1/namespaces/kube-system",
                get(|| async { StatusCode::FORBIDDEN }),
            )
            .fallback_service(api());
        assert_eq!(discover(&fake(limited)).await.unwrap().uid, None);
    }

    #[tokio::test]
    async fn fails_when_the_credential_is_wrong() {
        let router = Router::new().fallback(|| async { StatusCode::UNAUTHORIZED });
        let error = discover(&fake(router)).await.unwrap_err();
        assert_eq!(error.code, Code::BadCredential);
    }
}
