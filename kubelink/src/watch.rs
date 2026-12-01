//! Keeps one resource of one cluster current: list, watch, resume, and list again.

use std::sync::Arc;
use std::time::Duration;

use futures::{Stream, StreamExt};
use http_body_util::BodyExt;
use kube::client::Body;
use serde_json::Value;
use tokio::sync::{Notify, Semaphore};
use tokio::time::{Instant, sleep, timeout, timeout_at};

use crate::cluster::{Cluster, failure};
use crate::error::{Code, Error};
use crate::store::{Resource, State, Store, trim};

const PAGE: usize = 500;
const MAX_LINE: usize = 4 * 1024 * 1024;

#[derive(Debug, Clone, Copy)]
pub struct Timing {
    /// The first and the longest wait after a failure.
    pub retry: (Duration, Duration),
    /// The time between complete lists, which repair whatever a watch missed.
    pub resync: Duration,
    pub bad_credential: Duration,
    /// The API server ends a watch after this time.
    pub watch: Duration,
    /// The time between checks that the API server answers, and how long one may take.
    pub heartbeat: (Duration, Duration),
    /// New and removed kinds come in groups, so a discovery waits this long for more.
    pub settle: Duration,
}

impl Default for Timing {
    fn default() -> Self {
        let seconds = Duration::from_secs;
        Self {
            retry: (seconds(1), seconds(30)),
            resync: seconds(600),
            bad_credential: seconds(60),
            watch: seconds(290),
            heartbeat: (seconds(10), seconds(5)),
            settle: seconds(2),
        }
    }
}

pub struct Watcher {
    pub cluster: Cluster,
    pub store: Arc<Store>,
    pub resource: Resource,
    pub timing: Timing,
    /// Limits how many lists run at the same time on one cluster.
    pub lists: Arc<Semaphore>,
    /// Told about each change of a resource that defines other resources.
    pub kinds: Arc<Notify>,
}

impl Watcher {
    /// Runs until it is aborted.
    pub async fn run(self) {
        let mut position: Option<String> = None;
        let mut resync = Instant::now();
        let mut wait = self.timing.retry.0;
        loop {
            if position.is_none() || Instant::now() >= resync {
                match self.list().await {
                    Ok(version) => {
                        position = Some(version);
                        resync = Instant::now() + self.timing.resync;
                        self.mark(State::Live, None);
                    }
                    Err(error) => {
                        position = None;
                        self.pause(&error, &mut wait).await;
                        continue;
                    }
                }
            }
            let Some(from) = &mut position else { continue };
            let mut moved = false;
            let watch = self.watch(from, &mut moved);
            let ended = timeout_at(resync, watch).await.unwrap_or(Ok(()));
            if moved {
                wait = self.timing.retry.0;
            }
            match ended {
                // A server that only opens and closes watches must not cause a busy loop.
                Ok(()) if moved || Instant::now() >= resync => {}
                Ok(()) => self.sleep(&mut wait).await,
                Err(error) => {
                    if matches!(
                        error.code,
                        Code::Expired | Code::Forbidden | Code::NotFound | Code::TooLarge
                    ) {
                        position = None;
                    }
                    self.pause(&error, &mut wait).await;
                }
            }
        }
    }

    fn mark(&self, state: State, error: Option<String>) {
        self.store.mark(&self.resource, state, error);
    }

    async fn pause(&self, error: &Error, wait: &mut Duration) {
        match error.code {
            // Only the place in the changes is lost, not the cluster.
            Code::Expired => self.sleep(wait).await,
            Code::Forbidden => {
                self.mark(State::Denied, Some(error.message.clone()));
                sleep(self.timing.resync).await;
            }
            Code::BadCredential => {
                self.mark(State::Stale, Some(error.message.clone()));
                sleep(self.timing.bad_credential).await;
            }
            _ => {
                self.mark(State::Stale, Some(error.message.clone()));
                self.sleep(wait).await;
            }
        }
    }

    async fn sleep(&self, wait: &mut Duration) {
        sleep(*wait).await;
        *wait = (*wait * 2).min(self.timing.retry.1);
    }

    /// Replaces the stored objects by a complete list and returns the place in the changes after it.
    async fn list(&self) -> Result<String, Error> {
        let _permit = self.lists.acquire().await;
        let (mut objects, mut next, mut limit) = (Vec::new(), String::new(), PAGE);
        loop {
            let path = format!(
                "{}?limit={limit}&continue={}",
                self.resource.path(None),
                encode(&next)
            );
            let mut page = match self.cluster.get(&path).await {
                // The objects are large, so ask for fewer of them.
                Err(e) if e.code == Code::TooLarge && limit > 1 => {
                    limit = (limit / 8).max(1);
                    continue;
                }
                page => page?,
            };
            let Value::Array(items) = page["items"].take() else {
                return Err(Error::new(Code::Refused, "The list has no items."));
            };
            objects.extend(items.into_iter().map(|item| self.complete(item)));
            next = text(&page["metadata"]["continue"]);
            if next.is_empty() {
                self.store.replace(&self.resource, objects);
                return Ok(text(&page["metadata"]["resourceVersion"]));
            }
        }
    }

    /// The items of a list do not say what they are, but the objects of a watch do.
    fn complete(&self, mut object: Value) -> Value {
        if object.is_object() {
            object["apiVersion"] = self.resource.api_version().into();
            object["kind"] = self.resource.kind.clone().into();
        }
        trim(&self.resource, &mut object);
        object
    }

    async fn watch(&self, position: &mut String, moved: &mut bool) -> Result<(), Error> {
        let path = format!(
            "{}?watch=1&allowWatchBookmarks=true&timeoutSeconds={}&resourceVersion={}",
            self.resource.path(None),
            self.timing.watch.as_secs().max(1),
            encode(position)
        );
        let response = self.cluster.stream(&path).await?;
        self.mark(State::Live, None);
        let mut lines = std::pin::pin!(lines(response.into_body(), MAX_LINE));
        // The server ends the watch. This is for a server that cannot.
        let deadline = self.timing.watch + Duration::from_secs(30);
        let read = async {
            while let Some(line) = lines.next().await {
                self.event(&line?, position)?;
                *moved = true;
            }
            Ok(())
        };
        timeout(deadline, read)
            .await
            .unwrap_or_else(|_| Err(Error::new(Code::Unreachable, "The watch did not end.")))
    }

    fn event(&self, line: &[u8], position: &mut String) -> Result<(), Error> {
        let mut event: Value = serde_json::from_slice(line)
            .map_err(|_| Error::new(Code::Unreachable, "The watch ended in the middle."))?;
        let object = event["object"].take();
        let kind = event["type"].as_str().unwrap_or_default();
        if kind == "ERROR" {
            let code = object["code"].as_u64().and_then(|c| u16::try_from(c).ok());
            return Err(failure(code.unwrap_or(500), object.to_string().as_bytes()));
        }
        let version = text(&object["metadata"]["resourceVersion"]);
        match kind {
            "ADDED" | "MODIFIED" => self.store.put(&self.resource, self.complete(object)),
            "DELETED" => self.store.remove(&object),
            "BOOKMARK" => {}
            _ => return Err(Error::new(Code::Refused, "The watch has an unknown event.")),
        }
        if !version.is_empty() {
            *position = version;
        }
        self.mark(State::Live, None);
        if kind != "BOOKMARK" && defines_kinds(&self.resource) {
            self.kinds.notify_one();
        }
        Ok(())
    }
}

fn defines_kinds(resource: &Resource) -> bool {
    matches!(
        (resource.group.as_str(), resource.plural.as_str()),
        ("apiextensions.k8s.io", "customresourcedefinitions")
            | ("apiregistration.k8s.io", "apiservices")
    )
}

fn text(value: &Value) -> String {
    value.as_str().unwrap_or_default().to_owned()
}

/// A value for a query.
pub fn encode(value: &str) -> String {
    value.bytes().fold(String::new(), |mut out, b| {
        if b.is_ascii_alphanumeric() || b"-._~".contains(&b) {
            out.push(b as char);
        } else {
            out.push_str(&format!("%{b:02X}"));
        }
        out
    })
}

/// The lines of an answer. A line over the limit ends them with an error.
pub fn lines(body: Body, limit: usize) -> impl Stream<Item = Result<Vec<u8>, Error>> {
    let state = (body, Vec::<u8>::new(), 0usize, false);
    futures::stream::unfold(
        state,
        move |(mut body, mut buffer, mut seen, mut done)| async move {
            loop {
                if let Some(at) = buffer[seen..].iter().position(|b| *b == b'\n') {
                    let rest = buffer.split_off(seen + at + 1);
                    buffer.pop();
                    return Some((Ok(buffer), (body, rest, 0, done)));
                }
                seen = buffer.len();
                if done {
                    let last = std::mem::take(&mut buffer);
                    return (!last.is_empty()).then_some((Ok(last), (body, buffer, 0, true)));
                }
                if seen > limit {
                    let error = Error::new(Code::TooLarge, "A line of the cluster is too long.");
                    return Some((Err(error), (body, Vec::new(), 0, true)));
                }
                match body.frame().await {
                    Some(Ok(frame)) => {
                        if let Ok(data) = frame.into_data() {
                            buffer.extend_from_slice(&data);
                        }
                    }
                    Some(Err(e)) => {
                        let error = Error::new(
                            Code::Unreachable,
                            format!("The cluster closed the connection: {e}"),
                        );
                        return Some((Err(error), (body, Vec::new(), 0, true)));
                    }
                    None => done = true,
                }
            }
        },
    )
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::cluster::tests::fake;
    use crate::store::tests::{pod, pods, resource, uids};
    use axum::{
        Router,
        extract::Request,
        http::StatusCode,
        response::{IntoResponse, Response},
    };
    use serde_json::json;
    use std::collections::VecDeque;
    use std::sync::Mutex;
    use tokio::task::JoinHandle;

    pub fn fast() -> Timing {
        let ms = Duration::from_millis;
        Timing {
            retry: (ms(2), ms(10)),
            resync: Duration::from_secs(60),
            bad_credential: ms(20),
            watch: Duration::from_secs(60),
            heartbeat: (ms(10), ms(50)),
            settle: ms(5),
        }
    }

    /// Waits for something that another task does.
    pub async fn until(what: &str, test: impl Fn() -> bool) {
        for _ in 0..2000 {
            if test() {
                return;
            }
            sleep(Duration::from_millis(2)).await;
        }
        panic!("never happened: {what}");
    }

    pub enum Reply {
        Json(Value),
        Status(u16, Value),
        /// Lines, then the end.
        Ends(Vec<String>),
        /// Lines, then nothing more.
        Hangs(Vec<String>),
        /// Lines, then a broken connection.
        Breaks(Vec<String>),
    }
    use Reply::*;

    impl IntoResponse for Reply {
        fn into_response(self) -> Response {
            let chunks = |lines: Vec<String>| {
                let chunk = |l| Ok::<_, std::io::Error>(format!("{l}\n"));
                futures::stream::iter(lines.into_iter().map(chunk))
            };
            let body = axum::body::Body::from_stream;
            match self {
                Json(value) => axum::Json(value).into_response(),
                Status(code, value) => {
                    (StatusCode::from_u16(code).unwrap(), axum::Json(value)).into_response()
                }
                Ends(lines) => body(chunks(lines).boxed()).into_response(),
                Hangs(lines) => {
                    body(chunks(lines).chain(futures::stream::pending()).boxed()).into_response()
                }
                Breaks(lines) => {
                    let broken =
                        futures::stream::once(async { Err(std::io::Error::other("broken")) });
                    body(chunks(lines).chain(broken).boxed()).into_response()
                }
            }
        }
    }

    /// Answers lists and watches in the given order, and then nothing. It records each query.
    struct Server {
        store: Arc<Store>,
        seen: Arc<Mutex<Vec<String>>>,
        kinds: Arc<Notify>,
        task: JoinHandle<()>,
    }

    impl Drop for Server {
        fn drop(&mut self) {
            self.task.abort();
        }
    }

    impl Server {
        fn new(resource: Resource, replies: Vec<Reply>, timing: Timing) -> Self {
            let seen: Arc<Mutex<Vec<String>>> = Arc::default();
            let replies = Arc::new(Mutex::new(VecDeque::from(replies)));
            let log = seen.clone();
            let answer = move |request: Request| async move {
                let query = request.uri().query().unwrap_or_default().to_owned();
                log.lock().unwrap().push(query);
                let reply = replies.lock().unwrap().pop_front();
                match reply {
                    Some(reply) => reply.into_response(),
                    None => std::future::pending().await,
                }
            };
            let store = Arc::new(Store::new("e1".into()));
            let kinds = Arc::new(Notify::new());
            let watcher = Watcher {
                cluster: fake(Router::new().fallback(answer)).limited(Duration::from_secs(5), 2000),
                store: store.clone(),
                resource,
                timing,
                lists: Arc::new(Semaphore::new(1)),
                kinds: kinds.clone(),
            };
            let task = tokio::spawn(watcher.run());
            Self {
                store,
                seen,
                kinds,
                task,
            }
        }

        fn start(replies: Vec<Reply>) -> Self {
            Self::new(pods(), replies, fast())
        }

        async fn requests(&self, count: usize) -> Vec<String> {
            until(&format!("{count} requests"), || {
                self.seen.lock().unwrap().len() >= count
            })
            .await;
            self.seen.lock().unwrap().clone()
        }

        async fn has(&self, expected: &[&str]) {
            until(&format!("{expected:?}"), || self.uids() == expected).await;
        }

        fn uids(&self) -> Vec<String> {
            let page = self.store.changes("", 0, usize::MAX, usize::MAX);
            let mut all: Vec<String> = uids(&page).into_iter().map(str::to_owned).collect();
            all.sort();
            all
        }

        async fn state(&self, expected: State) {
            until(&format!("{expected:?}"), || {
                self.store.syncs().first().map(|s| s.sync.state) == Some(expected)
            })
            .await;
        }
    }

    fn list(version: u32, uids: &[&str]) -> Reply {
        page(version, uids, "")
    }

    fn page(version: u32, uids: &[&str], next: &str) -> Reply {
        let items: Vec<_> = uids.iter().map(|u| pod(u, 1)).collect();
        Json(
            json!({"metadata": {"resourceVersion": version.to_string(), "continue": next}, "items": items}),
        )
    }

    fn event(kind: &str, object: Value) -> String {
        json!({"type": kind, "object": object}).to_string()
    }

    fn bookmark(version: u32) -> String {
        event(
            "BOOKMARK",
            json!({"metadata": {"resourceVersion": version.to_string()}}),
        )
    }

    fn gone() -> String {
        event("ERROR", json!({"code": 410, "message": "too old"}))
    }

    #[tokio::test]
    async fn lists_and_follows_every_change() {
        let events = vec![
            event("ADDED", pod("c", 6)),
            event("MODIFIED", pod("a", 7)),
            event("DELETED", pod("b", 8)),
        ];
        let server = Server::start(vec![list(5, &["a", "b"]), Hangs(events)]);
        server.has(&["a", "c"]).await;
        server.state(State::Live).await;
        assert!(server.requests(2).await[1].contains("resourceVersion=5"));
        assert!(server.requests(2).await[1].contains("allowWatchBookmarks=true"));
        let page = server.store.changes("", 0, 9, usize::MAX);
        for object in page.objects {
            assert_eq!(object.object["kind"], "Thing");
            assert_eq!(object.object["apiVersion"], "v1");
        }
    }

    #[tokio::test]
    async fn resumes_after_the_last_change_without_a_new_list() {
        for end in [Ends, Breaks] {
            let lost = end(vec![event("ADDED", pod("b", 9))]);
            let server = Server::start(vec![list(5, &["a"]), lost, Hangs(vec![])]);
            assert!(server.requests(3).await[2].contains("resourceVersion=9"));
            server.has(&["a", "b"]).await;
        }
    }

    #[tokio::test]
    async fn resumes_after_a_bookmark() {
        let server = Server::start(vec![list(5, &[]), Ends(vec![bookmark(30)]), Hangs(vec![])]);
        assert!(server.requests(3).await[2].contains("resourceVersion=30"));
    }

    #[tokio::test]
    async fn lists_again_when_the_place_is_too_old() {
        for expired in [Ends(vec![gone()]), Status(410, json!({}))] {
            let replies = vec![
                list(5, &["a", "b"]),
                expired,
                list(50, &["b"]),
                Hangs(vec![]),
            ];
            let server = Server::start(replies);
            let seen = server.requests(4).await;
            assert!(seen[2].starts_with("limit=500"), "{}", seen[2]);
            assert!(seen[3].contains("resourceVersion=50"));
            server.has(&["b"]).await;
        }
    }

    #[tokio::test]
    async fn reads_a_list_in_pages_and_replaces_only_by_a_complete_one() {
        let replies = vec![
            list(1, &["old"]),
            Ends(vec![gone()]),
            page(5, &["a"], "t/1+"),
            Status(410, json!({})),
            page(6, &["a"], "t2"),
            page(6, &["b"], ""),
        ];
        let server = Server::start(replies);
        server.has(&["a", "b"]).await;
        let seen = server.requests(6).await;
        assert!(seen[3].ends_with("continue=t%2F1%2B"), "{}", seen[3]);
        assert!(seen[4].ends_with("continue="), "{}", seen[4]);
        assert!(seen[5].ends_with("continue=t2"));
    }

    #[tokio::test]
    async fn keeps_the_objects_of_a_list_that_did_not_finish() {
        let replies = vec![
            list(1, &["old"]),
            Ends(vec![gone()]),
            page(5, &["a"], "t"),
            Status(503, json!({})),
        ];
        let server = Server::start(replies);
        server.requests(5).await;
        assert_eq!(server.uids(), ["old"]);
        server.state(State::Stale).await;
    }

    #[tokio::test]
    async fn asks_for_fewer_objects_when_a_page_is_too_large() {
        let huge = Json(json!({"items": ["x".repeat(3000)]}));
        let server = Server::start(vec![huge, list(5, &["a"])]);
        server.has(&["a"]).await;
        assert!(server.requests(2).await[1].starts_with("limit=62"));
    }

    #[tokio::test]
    async fn lost_connections_make_the_objects_stale_and_never_gone() {
        let replies = vec![
            list(5, &["a"]),
            Status(503, json!({})),
            Status(503, json!({})),
        ];
        let server = Server::start(replies);
        server.requests(4).await;
        server.state(State::Stale).await;
        assert_eq!(server.uids(), ["a"]);
    }

    #[tokio::test]
    async fn is_live_again_after_the_connection_came_back() {
        let replies = vec![list(5, &["a"]), Status(503, json!({})), Hangs(vec![])];
        let server = Server::start(replies);
        server.requests(3).await;
        server.state(State::Live).await;
    }

    #[tokio::test]
    async fn refuses_a_cut_event_and_resumes_before_it() {
        let cut = r#"{"type":"ADDED","object":{"metadata":{"uid":"x""#.to_owned();
        let server = Server::start(vec![list(5, &["a"]), Ends(vec![cut]), Hangs(vec![])]);
        assert!(server.requests(3).await[2].contains("resourceVersion=5"));
        assert_eq!(server.uids(), ["a"]);
    }

    #[tokio::test]
    async fn denied_resources_wait_for_the_next_complete_list() {
        let timing = Timing {
            resync: Duration::from_millis(60),
            ..fast()
        };
        let no = Status(403, json!({"message": "no access"}));
        let server = Server::new(pods(), vec![no, list(5, &["a"])], timing);
        server.state(State::Denied).await;
        assert_eq!(server.requests(1).await.len(), 1);
        server.has(&["a"]).await;
        server.state(State::Live).await;
    }

    #[tokio::test]
    async fn a_wrong_credential_is_tried_again_later() {
        let server = Server::start(vec![
            Status(401, json!({"message": "expired token"})),
            list(5, &["a"]),
        ]);
        server.state(State::Stale).await;
        let error = server.store.syncs()[0].sync.error.clone();
        assert_eq!(error.as_deref(), Some("expired token"));
        server.has(&["a"]).await;
    }

    #[tokio::test]
    async fn a_complete_list_repairs_what_a_watch_missed() {
        let timing = Timing {
            resync: Duration::from_millis(30),
            ..fast()
        };
        let replies = vec![list(5, &["a", "missed"]), Hangs(vec![]), list(9, &["a"])];
        let server = Server::new(pods(), replies, timing);
        server.has(&["a", "missed"]).await;
        server.has(&["a"]).await;
    }

    #[tokio::test]
    async fn a_server_that_only_closes_watches_causes_no_busy_loop() {
        let mut replies = vec![list(5, &["a"])];
        replies.extend((0..1000).map(|_| Ends(vec![])));
        let server = Server::start(replies);
        sleep(Duration::from_millis(100)).await;
        let count = server.requests(1).await.len();
        assert!(count < 60, "{count}");
    }

    #[tokio::test]
    async fn tells_when_kinds_change_but_not_when_they_are_listed() {
        let crds = Resource {
            group: "apiextensions.k8s.io".into(),
            ..resource("customresourcedefinitions")
        };
        let watch = Hangs(vec![event("ADDED", pod("crd", 6))]);
        let server = Server::new(crds, vec![list(5, &["a"]), watch], fast());
        let told = timeout(Duration::from_secs(2), server.kinds.notified()).await;
        assert!(told.is_ok());

        let watch = Hangs(vec![event("ADDED", pod("b", 6))]);
        let server = Server::start(vec![list(5, &["a"]), watch]);
        server.has(&["a", "b"]).await;
        let told = timeout(Duration::from_millis(20), server.kinds.notified()).await;
        assert!(told.is_err());
    }

    async fn read(chunks: Vec<&'static str>, limit: usize) -> Vec<Result<String, Code>> {
        let answer = move || async move {
            let chunk = |c: &'static str| Ok::<_, std::io::Error>(c);
            axum::body::Body::from_stream(futures::stream::iter(chunks.into_iter().map(chunk)))
        };
        let router = Router::new().route("/x", axum::routing::get(answer));
        let body = fake(router).stream("/x").await.unwrap().into_body();
        lines(body, limit)
            .map(|l| l.map(|l| String::from_utf8(l).unwrap()).map_err(|e| e.code))
            .collect()
            .await
    }

    #[tokio::test]
    async fn finds_lines_across_chunks() {
        let found = read(vec!["a", "b\nc", "\n\n", "d\ne"], 100).await;
        let expected = ["ab", "c", "", "d", "e"].map(|l| Ok(l.to_owned()));
        assert_eq!(found, expected);
    }

    #[tokio::test]
    async fn stops_at_a_line_that_is_too_long() {
        let found = read(vec!["ok\n", "xxxxxxxx", "xxxxxxxx", "x\nmore\n"], 10).await;
        assert_eq!(found, [Ok("ok".to_owned()), Err(Code::TooLarge)]);
    }
}
