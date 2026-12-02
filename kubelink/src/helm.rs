//! Helm releases. They are read from the cluster without Helm. To change one, the helm program runs against a proxy that
//! holds the credential and lets it reach only the namespace of the release.

use std::collections::{BTreeMap, BTreeSet};
use std::fs::{self, DirBuilder};
use std::io::Read as _;
use std::path::{Path, PathBuf};
use std::process::Stdio;
use std::sync::Arc;
use std::time::Duration;

use axum::Router;
use axum::extract::{Request, State};
use axum::response::{IntoResponse, Response};
use base64::{Engine, engine::general_purpose::STANDARD};
use flate2::read::GzDecoder;
use http::{Method, StatusCode};
use http_body_util::BodyExt;
use kube::{Client, client::Body};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tokio::io::AsyncReadExt;
use tokio::process::Command;
use tokio::task::JoinHandle;

use crate::cluster::Cluster;
use crate::error::{Code, Error};
use crate::session::{Session, random};

/// A release of at most 1 MiB can be much larger once it is unpacked.
const MAX_RELEASE: u64 = 32 * 1024 * 1024;
const MAX_REQUEST: usize = 8 * 1024 * 1024;
const MAX_MESSAGE: usize = 2000;
/// For the change, and as much again for the way back.
const TIMEOUT: Duration = Duration::from_secs(11 * 60);

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Find {
    pub namespace: String,
    pub name: String,
    /// The latest, when there is none.
    #[serde(default)]
    pub revision: Option<u64>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Upgrade {
    pub namespace: String,
    pub name: String,
    /// The revision that was read. The release may not have moved on.
    pub revision: u64,
    /// YAML or JSON. These replace all of the values.
    pub values: String,
    /// The package of the same chart, in base64, for a chart with parts that the release does not hold.
    #[serde(default)]
    pub chart: Option<String>,
    /// Take fields that were changed directly in the cluster.
    #[serde(default)]
    pub force: bool,
    /// Also reach what is outside of the namespace.
    #[serde(default)]
    pub wide: bool,
    /// Only show what would be.
    #[serde(default)]
    pub dry: bool,
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Rollback {
    pub namespace: String,
    pub name: String,
    pub revision: u64,
    pub to: u64,
    #[serde(default)]
    pub force: bool,
    #[serde(default)]
    pub wide: bool,
}

#[derive(Debug, Serialize)]
pub struct Entry {
    pub revision: u64,
    pub status: String,
}

#[derive(Debug, Serialize)]
pub struct Chart {
    pub name: String,
    pub version: String,
    /// The release does not hold the parts of a chart with dependencies.
    pub complete: bool,
}

/// One object of a release, and if it is in another place than the namespace of the release.
#[derive(Debug, Serialize)]
pub struct Object {
    pub api_version: String,
    pub kind: String,
    pub name: String,
    pub namespace: Option<String>,
    pub outside: bool,
    /// It runs around a change, and is not a part of what is there after it.
    pub hook: bool,
    pub manifest: Value,
}

type Identity<'a> = (&'a str, &'a str, Option<&'a str>, &'a str, bool);

impl Object {
    fn identity(&self) -> Identity<'_> {
        let namespace = self.namespace.as_deref();
        (
            &self.api_version,
            &self.kind,
            namespace,
            &self.name,
            self.hook,
        )
    }
}

#[derive(Debug, Serialize)]
pub struct Release {
    pub revision: u64,
    pub status: String,
    pub chart: Chart,
    /// What was given.
    pub values: Value,
    /// What the chart gives without it.
    pub defaults: Value,
    pub schema: Option<Value>,
    pub objects: Vec<Object>,
    /// The fields have owners in the cluster, so a change by somebody else is a conflict.
    pub server_side: bool,
    pub history: Vec<Entry>,
}

#[derive(Debug, Serialize)]
pub struct Upgraded {
    pub revision: u64,
    pub status: String,
    /// As Helm reads them.
    pub values: Value,
    pub objects: Vec<Object>,
}

fn safe(value: &str, longest: usize) -> bool {
    let inner = |b: u8| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-' || b == b'.';
    let edge = |b: Option<&u8>| b.is_some_and(|b| b.is_ascii_lowercase() || b.is_ascii_digit());
    let bytes = value.as_bytes();
    bytes.len() <= longest
        && edge(bytes.first())
        && edge(bytes.last())
        && bytes.iter().all(|&b| inner(b))
}

/// Both become a part of a path and an argument of a program.
fn valid(namespace: &str, name: &str) -> Result<(), Error> {
    if safe(namespace, 63) && !namespace.contains('.') && safe(name, 53) {
        return Ok(());
    }
    Err(Error::invalid("The name of the release is not valid."))
}

/// The release as Helm stored it.
struct Stored {
    release: Value,
    history: Vec<Entry>,
}

impl Stored {
    fn current(&self) -> u64 {
        self.history.iter().map(|e| e.revision).max().unwrap_or(0)
    }

    fn text(&self, path: &str) -> String {
        text(&self.release, path)
    }
}

fn text(value: &Value, path: &str) -> String {
    let found = value.pointer(path).and_then(Value::as_str);
    found.unwrap_or_default().to_owned()
}

fn decode(secret: &Value) -> Result<Value, Error> {
    let broken = || Error::new(Code::Refused, "The release cannot be read.");
    let data = secret["data"]["release"].as_str().ok_or_else(broken)?;
    let inner = STANDARD.decode(data).map_err(|_| broken())?;
    let packed = STANDARD.decode(inner).map_err(|_| broken())?;
    let mut plain = Vec::new();
    // Old versions of Helm stored it as it is.
    if packed.starts_with(&[0x1f, 0x8b]) {
        GzDecoder::new(&packed[..])
            .take(MAX_RELEASE + 1)
            .read_to_end(&mut plain)
            .map_err(|_| broken())?;
    } else {
        plain = packed;
    }
    if plain.len() as u64 > MAX_RELEASE {
        return Err(Error::new(Code::TooLarge, "The release is too large."));
    }
    serde_json::from_slice(&plain).map_err(|_| broken())
}

async fn stored(cluster: &Cluster, find: &Find) -> Result<Stored, Error> {
    valid(&find.namespace, &find.name)?;
    let list = cluster
        .get(&format!(
            "/api/v1/namespaces/{}/secrets?labelSelector=owner%3Dhelm%2Cname%3D{}",
            find.namespace, find.name
        ))
        .await?;
    let items = list["items"].as_array().cloned().unwrap_or_default();
    let prefix = format!("sh.helm.release.v1.{}.v", find.name);
    let mut found: BTreeMap<u64, &Value> = BTreeMap::new();
    for item in &items {
        let name = text(item, "/metadata/name");
        if let Some(revision) = name.strip_prefix(&prefix).and_then(|r| r.parse().ok()) {
            found.insert(revision, item);
        }
    }
    let wanted = find.revision.or(found.keys().last().copied());
    let secret = wanted.and_then(|revision| found.get(&revision));
    let secret = secret.ok_or_else(|| Error::new(Code::NotFound, "There is no such release."))?;
    let history = found.iter().map(|(&revision, item)| Entry {
        revision,
        status: text(item, "/metadata/labels/status"),
    });
    Ok(Stored {
        release: decode(secret)?,
        history: history.collect(),
    })
}

fn flatten(value: Value, into: &mut Vec<Value>) {
    let listed = value["kind"].as_str().is_some_and(|k| k.ends_with("List"));
    match value["items"].as_array() {
        Some(items) if listed => {
            for item in items.clone() {
                flatten(item, into);
            }
        }
        _ if value["kind"].is_string() => into.push(value),
        _ => {}
    }
}

fn parse(release: &Value) -> Result<Vec<(Value, bool)>, Error> {
    // Helm takes the last of two keys that are the same.
    let options =
        serde_saphyr::options! { duplicate_keys: serde_saphyr::DuplicateKeyPolicy::LastWins };
    let read = |manifest: &str, hook: bool| -> Result<Vec<(Value, bool)>, Error> {
        let parts: Vec<Value> = serde_saphyr::from_multiple_with_options(manifest, options.clone())
            .map_err(|_| Error::new(Code::Refused, "The objects of the release cannot be read."))?;
        let mut all = Vec::new();
        for part in parts {
            flatten(part, &mut all);
        }
        Ok(all.into_iter().map(|object| (object, hook)).collect())
    };
    let mut found = read(&text(release, "/manifest"), false)?;
    for hook in release["hooks"].as_array().into_iter().flatten() {
        found.extend(read(&text(hook, "/manifest"), true)?);
    }
    Ok(found)
}

/// What a release consists of, and which of it is in another place than the release.
async fn objects(
    session: &Session,
    namespace: &str,
    release: &Value,
) -> Result<Vec<Object>, Error> {
    let found = parse(release)?;
    let mut offers = session.discovery().await?;
    let known = |offers: &crate::discovery::Discovery, object: &Value| {
        let same = |resource: &crate::discovery::Offer| {
            object["kind"] == json!(resource.resource.kind)
                && object["apiVersion"] == json!(resource.resource.api_version())
        };
        offers.resources.iter().find(|o| same(o)).cloned()
    };
    if found
        .iter()
        .any(|(object, _)| known(&offers, object).is_none())
    {
        offers = session.rediscover().await?;
    }
    let mut all = Vec::new();
    for (object, hook) in found {
        let namespaced = known(&offers, &object).map(|offer| offer.resource.namespaced);
        let own = text(&object, "/metadata/namespace");
        let own = if own.is_empty() {
            namespace.to_owned()
        } else {
            own
        };
        let name = match text(&object, "/metadata/name") {
            name if name.is_empty() => text(&object, "/metadata/generateName"),
            name => name,
        };
        all.push(Object {
            api_version: text(&object, "/apiVersion"),
            kind: text(&object, "/kind"),
            name,
            // Nobody knows where an unknown kind is.
            outside: namespaced != Some(true) || own != namespace,
            namespace: (namespaced != Some(false)).then_some(own),
            hook,
            manifest: object,
        });
    }
    all.sort_by(|a, b| a.identity().cmp(&b.identity()));
    Ok(all)
}

fn object_or_empty(value: &Value) -> Value {
    match value {
        Value::Object(_) => value.clone(),
        _ => json!({}),
    }
}

fn complete(release: &Value) -> bool {
    let needs = release.pointer("/chart/metadata/dependencies");
    needs.and_then(Value::as_array).is_none_or(Vec::is_empty)
}

pub async fn release(session: &Session, find: Find) -> Result<Release, Error> {
    let stored = stored(session.cluster(), &find).await?;
    let schema = stored.text("/chart/schema");
    let schema = STANDARD.decode(schema).ok();
    Ok(Release {
        revision: stored.release["version"].as_u64().unwrap_or(0),
        status: stored.text("/info/status"),
        chart: Chart {
            name: stored.text("/chart/metadata/name"),
            version: stored.text("/chart/metadata/version"),
            complete: complete(&stored.release),
        },
        values: object_or_empty(&stored.release["config"]),
        defaults: object_or_empty(&stored.release["chart"]["values"]),
        schema: schema.and_then(|schema| serde_json::from_slice(&schema).ok()),
        objects: objects(session, &find.namespace, &stored.release).await?,
        server_side: stored.text("/apply_method") == "ssa",
        history: stored.history,
    })
}

/// The release must be as it was when it was read, and no other change may be at work.
async fn unchanged(
    cluster: &Cluster,
    namespace: &str,
    name: &str,
    seen: u64,
) -> Result<Stored, Error> {
    let find = Find {
        namespace: namespace.to_owned(),
        name: name.to_owned(),
        revision: None,
    };
    let stored = stored(cluster, &find).await?;
    if stored.current() != seen {
        let text = format!("The release is at revision {} now.", stored.current());
        return Err(Error::new(Code::Conflict, text));
    }
    if stored.text("/info/status").starts_with("pending") {
        let text = "Another change of the release is at work.";
        return Err(Error::new(Code::Conflict, text));
    }
    Ok(stored)
}

/// A folder in memory that only this user can read. It is gone when it is dropped.
struct Folder(PathBuf);

impl Folder {
    fn new() -> Result<Self, Error> {
        let memory = Path::new("/dev/shm");
        let base = if memory.is_dir() {
            memory.to_owned()
        } else {
            std::env::temp_dir()
        };
        let path = base.join(format!("kubelink-{}", random()?));
        let mut builder = DirBuilder::new();
        #[cfg(unix)]
        std::os::unix::fs::DirBuilderExt::mode(&mut builder, 0o700);
        builder.create(&path).map_err(|_| unwritable())?;
        Ok(Self(path))
    }

    /// The name can come from a chart, so it may only lead down.
    fn write(&self, name: &str, data: &[u8]) -> Result<PathBuf, Error> {
        let parts: Vec<&str> = name.split('/').collect();
        let bad = |part: &&str| part.is_empty() || *part == "." || *part == "..";
        if parts.iter().any(bad) || name.contains(['\\', '\0']) {
            return Err(Error::invalid("The chart has a file with a wrong name."));
        }
        let path = self.0.join(name);
        let parent = path.parent().unwrap_or(&self.0);
        fs::create_dir_all(parent).map_err(|_| unwritable())?;
        fs::write(&path, data).map_err(|_| unwritable())?;
        Ok(path)
    }
}

impl Drop for Folder {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.0);
    }
}

fn unwritable() -> Error {
    Error::new(Code::Busy, "There is no place to work in at the moment.")
}

/// Writes the chart that the release holds.
fn unpack(folder: &Folder, release: &Value) -> Result<PathBuf, Error> {
    let broken = || Error::new(Code::Refused, "The release does not hold its chart.");
    let chart = &release["chart"];
    if !chart["metadata"].is_object() {
        return Err(broken());
    }
    let mut metadata = chart["metadata"].clone();
    // Their files are not here, and Helm refuses a chart whose dependencies are missing.
    if let Some(metadata) = metadata.as_object_mut() {
        metadata.remove("dependencies");
    }
    // JSON is YAML too.
    folder.write("chart/Chart.yaml", metadata.to_string().as_bytes())?;
    let values = object_or_empty(&chart["values"]).to_string();
    folder.write("chart/values.yaml", values.as_bytes())?;
    if let Some(schema) = chart["schema"].as_str().filter(|s| !s.is_empty()) {
        let schema = STANDARD.decode(schema).map_err(|_| broken())?;
        folder.write("chart/values.schema.json", &schema)?;
    }
    let files = ["templates", "files"].map(|k| chart[k].as_array().cloned().unwrap_or_default());
    for file in files.iter().flatten() {
        let name = text(file, "/name");
        let data = STANDARD.decode(text(file, "/data")).map_err(|_| broken())?;
        // A file of the same name would take the place of what is written above.
        if !matches!(
            name.as_str(),
            "Chart.yaml" | "values.yaml" | "values.schema.json"
        ) {
            folder.write(&format!("chart/{name}"), &data)?;
        }
    }
    Ok(folder.0.join("chart"))
}

/// What helm may ask of the API server.
fn allowed(namespace: &str, wide: bool, method: &Method, path: &str) -> bool {
    if !path.starts_with('/') || path.contains(['%', '\\']) || path.contains("//") {
        return false;
    }
    let parts: Vec<&str> = path[1..].split('/').collect();
    if parts.iter().any(|part| matches!(*part, "." | "..")) {
        return false;
    }
    if wide {
        return true;
    }
    match parts.as_slice() {
        ["openapi", ..] | ["version" | "api" | "apis"] | ["api", _] | ["apis", _] => {
            method == Method::GET
        }
        ["apis", _, _] => method == Method::GET,
        ["api", "v1", "namespaces", own] => method == Method::GET && *own == namespace,
        ["api", "v1", "namespaces", own, _, ..] | ["apis", _, _, "namespaces", own, _, ..] => {
            *own == namespace
        }
        _ => false,
    }
}

struct Gate {
    client: Client,
    token: String,
    namespace: String,
    wide: bool,
}

impl Gate {
    fn refuse(code: StatusCode, message: &str) -> Response {
        let reason = if code == StatusCode::FORBIDDEN {
            "Forbidden"
        } else {
            "InternalError"
        };
        let body = json!({"kind": "Status", "apiVersion": "v1", "status": "Failure", "message": message, "reason": reason, "code": code.as_u16()});
        (code, axum::Json(body)).into_response()
    }

    async fn pass(&self, request: Request) -> Response {
        let (parts, body) = request.into_parts();
        let path = parts.uri.path();
        let own = path
            .strip_prefix('/')
            .and_then(|p| p.strip_prefix(&self.token));
        let Some(path) = own else {
            return Self::refuse(StatusCode::NOT_FOUND, "There is nothing here.");
        };
        if !allowed(&self.namespace, self.wide, &parts.method, path) {
            let message = format!(
                "The change reaches outside of the namespace {}: {} {path}",
                self.namespace, parts.method
            );
            return Self::refuse(StatusCode::FORBIDDEN, &message);
        }
        let Ok(body) = axum::body::to_bytes(body, MAX_REQUEST).await else {
            return Self::refuse(StatusCode::PAYLOAD_TOO_LARGE, "The request is too large.");
        };
        let query = parts.uri.query().map(|q| format!("?{q}"));
        let uri = format!("{path}{}", query.unwrap_or_default());
        let mut forward = http::Request::builder().method(parts.method).uri(uri);
        for (name, value) in &parts.headers {
            let kept = !matches!(
                name.as_str(),
                "host"
                    | "authorization"
                    | "connection"
                    | "upgrade"
                    | "transfer-encoding"
                    | "content-length"
                    | "te"
                    | "trailer"
                    | "keep-alive"
            );
            if kept && !name.as_str().starts_with("impersonate") {
                forward = forward.header(name, value);
            }
        }
        let Ok(forward) = forward.body(Body::from(body.to_vec())) else {
            return Self::refuse(StatusCode::BAD_REQUEST, "The request is not valid.");
        };
        match self.client.send(forward).await {
            Ok(answer) => {
                let (mut head, body) = answer.into_parts();
                for name in ["connection", "transfer-encoding", "keep-alive"] {
                    head.headers.remove(name);
                }
                Response::from_parts(head, axum::body::Body::new(body.map_err(axum::Error::new)))
            }
            Err(error) => Self::refuse(StatusCode::BAD_GATEWAY, &Error::from(error).message),
        }
    }
}

/// Serves the cluster to one run of helm. Who does not know the token gets nothing.
struct Proxy {
    url: String,
    secret: String,
    task: JoinHandle<()>,
}

impl Drop for Proxy {
    fn drop(&mut self) {
        self.task.abort();
    }
}

impl Proxy {
    async fn open(client: Client, namespace: &str, wide: bool) -> Result<Self, Error> {
        let busy = |_| Error::new(Code::Busy, "There is no free port at the moment.");
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0")
            .await
            .map_err(busy)?;
        let address = listener.local_addr().map_err(busy)?;
        let token = random()?;
        let gate = Arc::new(Gate {
            client,
            token: token.clone(),
            namespace: namespace.to_owned(),
            wide,
        });
        let router = Router::new()
            .fallback(async |State(gate): State<Arc<Gate>>, request: Request| {
                gate.pass(request).await
            })
            .with_state(gate);
        let task = tokio::spawn(async move {
            let _ = axum::serve(listener, router).await;
        });
        Ok(Self {
            url: format!("http://{address}/{token}"),
            secret: token,
            task,
        })
    }
}

/// The last of the text: that is where helm says what went wrong.
fn last(text: &str, secret: &str) -> String {
    let text = text.replace(secret, "…");
    let text = text.trim().strip_prefix("Error: ").unwrap_or(text.trim());
    let skip = text.chars().count().saturating_sub(MAX_MESSAGE);
    text.chars().skip(skip).collect()
}

async fn limited(reader: impl tokio::io::AsyncRead + Unpin, most: u64) -> std::io::Result<Vec<u8>> {
    let mut data = Vec::new();
    let mut reader = reader.take(most + 1);
    reader.read_to_end(&mut data).await?;
    Ok(data)
}

/// The helm program, and how long it may run.
pub struct Helm {
    program: PathBuf,
    timeout: Duration,
}

impl Default for Helm {
    fn default() -> Self {
        let program = std::env::var_os("KUBELINK_HELM").unwrap_or_else(|| "helm".into());
        Self {
            program: program.into(),
            timeout: TIMEOUT,
        }
    }
}

impl Helm {
    async fn run(
        &self,
        folder: &Folder,
        proxy: &Proxy,
        arguments: &[&str],
    ) -> Result<Vec<u8>, Error> {
        let home = |name: &str| folder.0.join("home").join(name);
        let missing = |_| Error::new(Code::Refused, "The helm program does not run.");
        let mut child = Command::new(&self.program)
            .args(arguments)
            .env_clear()
            .env("PATH", std::env::var_os("PATH").unwrap_or_default())
            .env("HOME", home(""))
            .env("TMPDIR", &folder.0)
            .env("HELM_CACHE_HOME", home("cache"))
            .env("HELM_CONFIG_HOME", home("config"))
            .env("HELM_DATA_HOME", home("data"))
            .env("HELM_DRIVER", "secret")
            .env("HELM_KUBEAPISERVER", &proxy.url)
            .env("KUBECONFIG", home("none"))
            .current_dir(&folder.0)
            .stdin(Stdio::null())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .kill_on_drop(true)
            .spawn()
            .map_err(missing)?;
        let (out, err) = (child.stdout.take(), child.stderr.take());
        let (Some(out), Some(err)) = (out, err) else {
            return Err(Error::new(Code::Refused, "The helm program does not run."));
        };
        let work = async {
            let err = async {
                let mut err = err;
                let kept = limited(&mut err, 64 * 1024).await;
                // The rest is read too, or the program would wait for ever.
                let _ = tokio::io::copy(&mut err, &mut tokio::io::sink()).await;
                kept
            };
            let (out, err) = tokio::join!(limited(out, 2 * MAX_RELEASE), err);
            let (out, err) = (out.map_err(missing)?, err.map_err(missing)?);
            if out.len() as u64 > 2 * MAX_RELEASE {
                return Err(Error::new(
                    Code::TooLarge,
                    "The answer of helm is too large.",
                ));
            }
            let status = child.wait().await.map_err(missing)?;
            if status.success() {
                return Ok(out);
            }
            let message = last(&String::from_utf8_lossy(&err), &proxy.secret);
            Err(Error::new(Code::Refused, message))
        };
        let late = || Error::new(Code::Unreachable, "Helm did not end in time.");
        tokio::time::timeout(self.timeout, work)
            .await
            .unwrap_or_else(|_| Err(late()))
    }

    pub async fn upgrade(&self, session: &Session, request: Upgrade) -> Result<Upgraded, Error> {
        valid(&request.namespace, &request.name)?;
        let values: Value = serde_saphyr::from_str(&request.values)
            .map_err(|_| Error::invalid("The values are not valid YAML."))?;
        if !matches!(values, Value::Object(_) | Value::Null) {
            return Err(Error::invalid("The values are not a map."));
        }
        let cluster = session.cluster();
        let (namespace, name) = (&request.namespace, &request.name);
        let stored = unchanged(cluster, namespace, name, request.revision).await?;
        let folder = Folder::new()?;
        let chart = match &request.chart {
            Some(package) => {
                let package = STANDARD
                    .decode(package)
                    .map_err(|_| Error::invalid("The chart is not valid."))?;
                folder.write("chart.tgz", &package)?
            }
            None if complete(&stored.release) => unpack(&folder, &stored.release)?,
            None => return Err(needs_chart()),
        };
        let old = object_or_empty(&stored.release["config"]).to_string();
        let old = folder.write("old.yaml", old.as_bytes())?;
        let new = folder.write("new.yaml", request.values.as_bytes())?;
        let proxy = Proxy::open(cluster.client().clone(), namespace, request.wide).await?;
        let server_side = stored.text("/apply_method") == "ssa";
        let run = async |values: &Path, dry: bool| -> Result<Value, Error> {
            let (chart, values) = (chart.display().to_string(), values.display().to_string());
            let mut arguments = vec!["upgrade", name, &chart, "--namespace", namespace];
            arguments.extend(["--reset-values", "--values", &values, "--output", "json"]);
            match dry {
                true => arguments.push("--dry-run=server"),
                false => arguments.extend(["--rollback-on-failure", "--timeout", "5m"]),
            }
            if request.force && server_side {
                arguments.push("--force-conflicts");
            }
            let answer = self.run(&folder, &proxy, &arguments).await?;
            serde_json::from_slice(&answer)
                .map_err(|_| Error::new(Code::Refused, "The answer of helm is not valid."))
        };
        // With the same values, the chart must give what is there. Otherwise parts of it are missing, and with them
        // objects would go away.
        let same = run(&old, true).await?;
        let metadata = |release: &Value| {
            ["name", "version"].map(|k| text(release, &format!("/chart/metadata/{k}")))
        };
        if metadata(&same) != metadata(&stored.release) {
            return Err(Error::invalid(
                "The package is another chart, or another version of it.",
            ));
        }
        let there = objects(session, namespace, &stored.release).await?;
        let now = objects(session, namespace, &same).await?;
        let identities = |all: &[Object]| -> BTreeSet<String> {
            let all = all.iter().map(|o| format!("{:?}", o.identity()));
            all.collect()
        };
        if identities(&now) != identities(&there) {
            return Err(needs_chart());
        }
        let done = run(&new, request.dry).await?;
        Ok(Upgraded {
            revision: done["version"].as_u64().unwrap_or(0),
            status: text(&done, "/info/status"),
            values: object_or_empty(&done["config"]),
            objects: objects(session, namespace, &done).await?,
        })
    }

    pub async fn rollback(&self, session: &Session, request: Rollback) -> Result<Entry, Error> {
        valid(&request.namespace, &request.name)?;
        let cluster = session.cluster();
        let (namespace, name) = (&request.namespace, &request.name);
        let stored = unchanged(cluster, namespace, name, request.revision).await?;
        if !stored.history.iter().any(|e| e.revision == request.to) {
            let text = "The cluster does not have this revision of the release any more.";
            return Err(Error::new(Code::NotFound, text));
        }
        let folder = Folder::new()?;
        let proxy = Proxy::open(cluster.client().clone(), namespace, request.wide).await?;
        let to = request.to.to_string();
        let mut arguments = vec!["rollback", name, &to, "--namespace", namespace];
        arguments.extend(["--wait", "--timeout", "5m"]);
        if request.force && stored.text("/apply_method") == "ssa" {
            arguments.push("--force-conflicts");
        }
        self.run(&folder, &proxy, &arguments).await?;
        let find = Find {
            namespace: namespace.clone(),
            name: name.clone(),
            revision: None,
        };
        let now = self::stored(cluster, &find).await?;
        Ok(Entry {
            revision: now.current(),
            status: now.text("/info/status"),
        })
    }
}

fn needs_chart() -> Error {
    Error::invalid(
        "The release does not hold all of its chart. Give the package of the same chart and version.",
    )
}

/// What a release is stored as, for tests.
#[cfg(test)]
pub fn secret(name: &str, revision: u64, release: &Value) -> Value {
    use std::io::Write;
    let mut packer = flate2::write::GzEncoder::new(Vec::new(), flate2::Compression::fast());
    packer.write_all(release.to_string().as_bytes()).unwrap();
    let data = STANDARD.encode(STANDARD.encode(packer.finish().unwrap()));
    let labels: serde_json::Map<String, Value> = [("status", text(release, "/info/status"))]
        .into_iter()
        .map(|(k, v)| (k.to_owned(), json!(v)))
        .collect();
    json!({"metadata": {"name": format!("sh.helm.release.v1.{name}.v{revision}"), "labels": labels}, "data": {"release": data}})
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::session::tests::Api;
    use std::io::Write;

    fn chart() -> Value {
        json!({
            "metadata": {"name": "shop", "version": "1.0.0", "apiVersion": "v2"},
            "values": {"replicas": 1},
            "templates": [{"name": "templates/web.yaml", "data": STANDARD.encode("kind: Pod")}],
            "files": [{"name": "README.md", "data": STANDARD.encode("hello")}],
            "schema": STANDARD.encode(r#"{"type":"object"}"#),
        })
    }

    const HOOK: &str = "apiVersion: v1\nkind: Pod\nmetadata:\n  name: test\n";
    const MANIFEST: &str = "---\napiVersion: v1\nkind: Pod\nmetadata:\n  name: web\n---\napiVersion: v1\nkind: Node\nmetadata:\n  name: node-1\n---\napiVersion: example.com/v1\nkind: Widget\nmetadata:\n  name: w\n  namespace: other\n";

    fn stored(revision: u64, status: &str) -> Value {
        json!({"name": "shop", "version": revision, "info": {"status": status}, "config": {"replicas": 2}, "chart": chart(), "manifest": MANIFEST, "hooks": [{"manifest": HOOK}], "apply_method": "ssa"})
    }

    fn api(releases: &[(u64, Value)]) -> Api {
        let api = Api::new();
        let secrets: Vec<Value> = releases
            .iter()
            .map(|(r, v)| secret("shop", *r, v))
            .collect();
        api.change(|inner| {
            inner.core[0]["kind"] = json!("Pod");
            inner.core[1]["kind"] = json!("Node");
            if let Ok(extra) = &mut inner.extra {
                extra[0]["kind"] = json!("Widget");
            }
            inner.objects.insert("secrets".into(), secrets);
        });
        api
    }

    fn two() -> Api {
        api(&[(1, stored(1, "superseded")), (2, stored(2, "deployed"))])
    }

    fn find(revision: Option<u64>) -> Find {
        Find {
            namespace: "ns".into(),
            name: "shop".into(),
            revision,
        }
    }

    /// A helm that answers with its arguments, or with what the script says.
    struct Fake(Folder, Helm);

    impl Fake {
        fn new(script: &str) -> Self {
            let folder = Folder::new().unwrap();
            let program = folder
                .write("helm", format!("#!/bin/sh\n{script}\n").as_bytes())
                .unwrap();
            use std::os::unix::fs::PermissionsExt;
            fs::set_permissions(&program, fs::Permissions::from_mode(0o700)).unwrap();
            let timeout = Duration::from_secs(5);
            Self(folder, Helm { program, timeout })
        }

        /// Answers every upgrade with the manifest, and writes down how it was called.
        fn echo(manifest: &str, version: &str) -> Self {
            let folder = Folder::new().unwrap();
            let answer = json!({"version": 3, "info": {"status": "deployed"}, "manifest": manifest, "chart": {"metadata": {"name": "shop", "version": version}}, "hooks": [{"manifest": HOOK}]});
            let answer = folder
                .write("answer", answer.to_string().as_bytes())
                .unwrap();
            let log = folder.0.join("log");
            let script = format!(
                "echo \"$@\" >>{log}; env >{log}.env; cat new.yaml old.yaml >{log}.values; cp -r chart {log}.chart 2>/dev/null; cat {answer}",
                log = log.display(),
                answer = answer.display()
            );
            Self(folder, Self::new_in(&script))
        }

        fn new_in(script: &str) -> Helm {
            let Fake(folder, helm) = Self::new(script);
            // The program stays for as long as the test.
            std::mem::forget(folder);
            helm
        }

        fn log(&self, kind: &str) -> String {
            fs::read_to_string(self.0.0.join(format!("log{kind}"))).unwrap_or_default()
        }
    }

    fn change() -> Upgrade {
        Upgrade {
            namespace: "ns".into(),
            name: "shop".into(),
            revision: 2,
            values: "replicas: 5\n".into(),
            chart: None,
            force: false,
            wide: false,
            dry: false,
        }
    }

    #[tokio::test]
    async fn reads_the_latest_release() {
        let session = two().session();
        let found = release(&session, find(None)).await.unwrap();
        assert_eq!((found.revision, found.status.as_str()), (2, "deployed"));
        assert_eq!(found.values, json!({"replicas": 2}));
        assert_eq!(found.defaults, json!({"replicas": 1}));
        assert_eq!(found.schema, Some(json!({"type": "object"})));
        assert!(found.server_side && found.chart.complete);
        let history: Vec<_> = found.history.iter().map(|e| e.revision).collect();
        assert_eq!(history, [1, 2]);
        let places: Vec<_> = found
            .objects
            .iter()
            .map(|o| (o.name.as_str(), o.namespace.as_deref(), o.outside))
            .collect();
        let expected = [
            ("w", Some("other"), true),
            ("node-1", None, true),
            ("test", Some("ns"), false),
            ("web", Some("ns"), false),
        ];
        assert_eq!(places, expected);
    }

    #[tokio::test]
    async fn reads_one_revision_and_says_when_there_is_none() {
        let session = two().session();
        let found = release(&session, find(Some(1))).await.unwrap();
        assert_eq!(found.revision, 1);
        for missing in [find(Some(9)), find(Some(0))] {
            let error = release(&session, missing).await.unwrap_err();
            assert_eq!(error.code, Code::NotFound);
        }
        let error = release(&api(&[]).session(), find(None)).await.unwrap_err();
        assert_eq!(error.code, Code::NotFound);
    }

    #[tokio::test]
    async fn refuses_names_that_lead_elsewhere() {
        let session = two().session();
        let long = "a".repeat(54);
        for (namespace, name) in [
            ("ns", "../x"),
            ("ns", "a/b"),
            ("ns", ""),
            ("ns", "-x"),
            ("ns", "a%2fb"),
            ("", "a"),
            ("n.s", "a"),
            ("..", "a"),
            ("ns", long.as_str()),
            ("ns", "A"),
        ] {
            let mut find = find(None);
            (find.namespace, find.name) = (namespace.into(), name.into());
            let error = release(&session, find).await.unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{namespace} {name}");
        }
    }

    #[test]
    fn refuses_a_release_that_is_broken_or_too_large() {
        let wrap =
            |data: &[u8]| json!({"data": {"release": STANDARD.encode(STANDARD.encode(data))}});
        for broken in [json!({}), wrap(b"{"), wrap(&[0x1f, 0x8b, 1, 2])] {
            assert_eq!(decode(&broken).unwrap_err().code, Code::Refused);
        }
        assert_eq!(decode(&wrap(b"{\"a\":1}")).unwrap(), json!({"a": 1}));
        let mut packer = flate2::write::GzEncoder::new(Vec::new(), flate2::Compression::fast());
        let mega = vec![b' '; 1024 * 1024];
        for _ in 0..33 {
            packer.write_all(&mega).unwrap();
        }
        let bomb = wrap(&packer.finish().unwrap());
        assert_eq!(decode(&bomb).unwrap_err().code, Code::TooLarge);
    }

    #[tokio::test]
    async fn upgrades_with_the_chart_of_the_release() {
        let fake = Fake::echo(MANIFEST, "1.0.0");
        let done = fake.1.upgrade(&two().session(), change()).await.unwrap();
        assert_eq!((done.revision, done.status.as_str()), (3, "deployed"));
        assert!(
            done.objects
                .iter()
                .any(|o| o.name == "test" && o.hook && !o.outside)
        );
        let log = fake.log("");
        let runs: Vec<&str> = log.lines().collect();
        assert_eq!(runs.len(), 2, "{log}");
        assert!(runs[0].contains("--dry-run=server") && runs[0].contains("old.yaml"));
        assert!(runs[1].starts_with("upgrade shop /"));
        assert!(runs[1].contains("--namespace ns --reset-values --values"));
        assert!(runs[1].contains("new.yaml"));
        assert!(runs[1].ends_with("--rollback-on-failure --timeout 5m"));
        assert_eq!(fake.log(".values"), "replicas: 5\n{\"replicas\":2}");
        assert_eq!(fake.log(".chart/values.yaml"), "{\"replicas\":1}");
        assert_eq!(fake.log(".chart/templates/web.yaml"), "kind: Pod");
        assert_eq!(fake.log(".chart/README.md"), "hello");
        assert!(fake.log(".chart/Chart.yaml").contains("\"shop\""));
        let env = fake.log(".env");
        assert!(env.contains("HELM_KUBEAPISERVER=http://127.0.0.1:"));
        assert!(!env.contains("CARGO"), "{env}");
        // Nothing of it is left.
        let folder = env.lines().find_map(|l| l.strip_prefix("TMPDIR=")).unwrap();
        assert!(!Path::new(folder).exists());
    }

    #[tokio::test]
    async fn only_shows_what_would_be() {
        let fake = Fake::echo(MANIFEST, "1.0.0");
        let mut request = change();
        request.dry = true;
        fake.1.upgrade(&two().session(), request).await.unwrap();
        let log = fake.log("");
        assert_eq!(log.matches("--dry-run=server").count(), 2);
        assert!(!log.contains("--rollback-on-failure"));
    }

    #[tokio::test]
    async fn takes_fields_only_when_asked_and_only_where_they_have_owners() {
        for (force, method, expected) in [
            (true, "ssa", true),
            (false, "ssa", false),
            (true, "", false),
        ] {
            let mut release = stored(2, "deployed");
            release["apply_method"] = json!(method);
            let fake = Fake::echo(MANIFEST, "1.0.0");
            let mut request = change();
            request.force = force;
            let session = api(&[(2, release)]).session();
            fake.1.upgrade(&session, request).await.unwrap();
            assert_eq!(fake.log("").contains("--force-conflicts"), expected);
        }
    }

    #[tokio::test]
    async fn refuses_a_release_that_moved_on() {
        let fake = Fake::echo(MANIFEST, "1.0.0");
        let mut request = change();
        request.revision = 1;
        let error = fake.1.upgrade(&two().session(), request).await.unwrap_err();
        assert_eq!(error.code, Code::Conflict);
        let pending = api(&[(2, stored(2, "pending-upgrade"))]).session();
        let error = fake.1.upgrade(&pending, change()).await.unwrap_err();
        assert_eq!(error.code, Code::Conflict);
        assert_eq!(fake.log(""), "");
    }

    #[tokio::test]
    async fn asks_for_the_chart_when_the_release_does_not_hold_all_of_it() {
        let mut release = stored(2, "deployed");
        release["chart"]["metadata"]["dependencies"] = json!([{"name": "db"}]);
        let session = api(&[(2, release)]).session();
        let fake = Fake::echo(MANIFEST, "1.0.0");
        let error = fake.1.upgrade(&session, change()).await.unwrap_err();
        assert_eq!((error.code, fake.log("").as_str()), (Code::Invalid, ""));
        // With the package it goes.
        let mut request = change();
        request.chart = Some(STANDARD.encode("package"));
        fake.1.upgrade(&session, request).await.unwrap();
        assert!(fake.log("").contains("/chart.tgz "));
        // Parts that nobody declared are seen by what is missing.
        let less = Fake::echo(
            "apiVersion: v1\nkind: Pod\nmetadata:\n  name: web\n",
            "1.0.0",
        );
        let error = less
            .1
            .upgrade(&two().session(), change())
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Invalid);
        assert!(!less.log("").contains("--rollback-on-failure"));
    }

    #[tokio::test]
    async fn refuses_the_package_of_another_version() {
        let fake = Fake::echo(MANIFEST, "2.0.0");
        let mut request = change();
        request.chart = Some(STANDARD.encode("package"));
        let error = fake.1.upgrade(&two().session(), request).await.unwrap_err();
        assert!(
            error.message.contains("another version"),
            "{}",
            error.message
        );
        assert!(!fake.log("").contains("--rollback-on-failure"));
    }

    #[tokio::test]
    async fn refuses_values_that_are_not_a_map() {
        let fake = Fake::echo(MANIFEST, "1.0.0");
        for values in ["a: [", "- a", "text", "1"] {
            let mut request = change();
            request.values = values.into();
            let error = fake.1.upgrade(&two().session(), request).await.unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{values}");
        }
        assert_eq!(fake.log(""), "");
    }

    #[test]
    fn a_chart_cannot_write_beside_its_folder() {
        let folder = Folder::new().unwrap();
        for name in ["../x", "a/../../x", "/etc/x", "a//b", "", "a\\b", "./a"] {
            let mut release = stored(2, "deployed");
            release["chart"]["files"][0]["name"] = json!(name);
            assert!(unpack(&folder, &release).is_err(), "{name}");
        }
        let mut release = stored(2, "deployed");
        release["chart"]["files"][0]["name"] = json!("values.yaml");
        let chart = unpack(&folder, &release).unwrap();
        let values = fs::read_to_string(chart.join("values.yaml")).unwrap();
        assert_eq!(values, "{\"replicas\":1}");
        use std::os::unix::fs::PermissionsExt;
        let mode = fs::metadata(&folder.0).unwrap().permissions().mode();
        assert_eq!(mode & 0o777, 0o700);
    }

    #[tokio::test]
    async fn reports_what_helm_says_without_the_secret() {
        let script = "echo \"Error: cannot reach $HELM_KUBEAPISERVER/x\" >&2; exit 1";
        let fake = Fake::new(script);
        let error = fake
            .1
            .upgrade(&two().session(), change())
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Refused);
        assert!(error.message.starts_with("cannot reach http://127.0.0.1:"));
        assert!(error.message.ends_with("/…/x"), "{}", error.message);
        let long = last(&"x".repeat(5000), "secret");
        assert_eq!(long.len(), MAX_MESSAGE);
    }

    #[tokio::test]
    async fn stops_helm_when_it_takes_too_long() {
        let mut fake = Fake::new("exec sleep 60");
        fake.1.timeout = Duration::from_millis(100);
        let error = fake
            .1
            .upgrade(&two().session(), change())
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Unreachable);
        fake.1.program = "/does/not/exist".into();
        let error = fake
            .1
            .upgrade(&two().session(), change())
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Refused);
    }

    #[tokio::test]
    async fn rolls_back_to_a_revision_that_is_still_there() {
        let fake = Fake::echo(MANIFEST, "1.0.0");
        let back = |revision, to| Rollback {
            namespace: "ns".into(),
            name: "shop".into(),
            revision,
            to,
            force: true,
            wide: false,
        };
        let session = two().session();
        let done = fake.1.rollback(&session, back(2, 1)).await.unwrap();
        assert_eq!(done.revision, 2);
        let log = fake.log("");
        assert_eq!(
            log.trim(),
            "rollback shop 1 --namespace ns --wait --timeout 5m --force-conflicts"
        );
        for (revision, to, code) in [(1, 1, Code::Conflict), (2, 7, Code::NotFound)] {
            let error = fake.1.rollback(&session, back(revision, to)).await;
            assert_eq!(error.unwrap_err().code, code);
        }
    }

    #[test]
    fn reaches_only_the_namespace_of_the_release() {
        let get = Method::GET;
        for path in [
            "/version",
            "/api",
            "/api/v1",
            "/apis",
            "/apis/apps",
            "/apis/apps/v1",
            "/openapi/v2",
            "/openapi/v3/apis/apps/v1",
            "/api/v1/namespaces/ns",
            "/api/v1/namespaces/ns/secrets",
            "/apis/apps/v1/namespaces/ns/deployments/web",
        ] {
            assert!(allowed("ns", false, &get, path), "{path}");
        }
        for path in [
            "/api/v1/namespaces/ns/secrets",
            "/apis/apps/v1/namespaces/ns/deployments/web",
        ] {
            assert!(allowed("ns", false, &Method::PATCH, path), "{path}");
        }
        let elsewhere = [
            "/api/v1/namespaces/other/secrets",
            "/api/v1/namespaces",
            "/api/v1/nodes",
            "/api/v1/secrets",
            "/apis/apps/v1/deployments",
            "/apis/rbac.authorization.k8s.io/v1/clusterroles/admin",
            "/apis/apps/v1/namespaces/other/deployments/web",
            "/apis/apps/v1/namespaces/ns",
            "/metrics",
        ];
        for path in elsewhere {
            assert!(!allowed("ns", false, &get, path), "{path}");
            assert!(allowed("ns", true, &get, path), "{path}");
        }
        for path in [
            "/api/v1/namespaces/ns/../other/secrets",
            "/api/v1/namespaces/ns/./secrets",
            "/api/v1/namespaces/ns%2fsecrets",
            "/api/v1/namespaces/ns//secrets",
            "api/v1",
            "",
        ] {
            for wide in [false, true] {
                assert!(!allowed("ns", wide, &get, path), "{path}");
            }
        }
        for path in ["/api/v1/namespaces/ns", "/openapi/v2", "/apis/apps/v1"] {
            assert!(!allowed("ns", false, &Method::DELETE, path), "{path}");
        }
    }

    #[tokio::test]
    async fn the_proxy_answers_only_who_knows_its_token() {
        use axum::http::HeaderMap;
        let server = Router::new().fallback(
            async |method: Method, uri: http::Uri, headers: HeaderMap, body: String| {
                let mut names: Vec<_> = headers.keys().map(|k| k.as_str().to_owned()).collect();
                names.sort();
                format!("{method} {uri} {} {body}", names.join(","))
            },
        );
        let client = Client::new(server, "default");
        let proxy = Proxy::open(client, "ns", false).await.unwrap();
        let address = proxy.url.strip_prefix("http://").unwrap();
        let (address, token) = address.split_once('/').unwrap();
        let ask = async |path: String| {
            use tokio::io::AsyncWriteExt;
            let mut socket = tokio::net::TcpStream::connect(address).await.unwrap();
            let request = format!(
                "POST {path} HTTP/1.1\r\nhost: x\r\nauthorization: Bearer x\r\nimpersonate-user: root\r\naccept: a\r\ncontent-type: t\r\ncontent-length: 2\r\nconnection: close\r\n\r\nhi"
            );
            socket.write_all(request.as_bytes()).await.unwrap();
            let mut answer = String::new();
            socket.read_to_string(&mut answer).await.unwrap();
            answer
        };
        let pods = "/api/v1/namespaces/ns/pods?a=b";
        let answer = ask(format!("/{token}{pods}")).await;
        let expected = format!("POST {pods} accept,content-type hi");
        assert!(answer.ends_with(&expected), "{answer}");
        for path in [pods.to_owned(), format!("/{}{pods}", "0".repeat(64))] {
            assert!(ask(path).await.starts_with("HTTP/1.1 404"));
        }
        let other = ask(format!("/{token}/api/v1/namespaces/other/pods")).await;
        assert!(other.starts_with("HTTP/1.1 403"));
        assert!(other.contains("outside of the namespace ns"));
        let address = address.to_owned();
        drop(proxy);
        crate::watch::tests::until("the proxy is gone", || {
            std::net::TcpStream::connect(&address).is_err()
        })
        .await;
    }
}
