//! The running connections: one session for each cluster that Coolify connected.

use std::collections::HashMap;
use std::sync::{Arc, Mutex, MutexGuard, RwLock};

use serde::Serialize;
use tokio::sync::{Notify, Semaphore};
use tokio::task::JoinHandle;
use tokio::time::{MissedTickBehavior, interval, sleep, timeout};
use tokio_util::task::AbortOnDropHandle;

use crate::cluster::Cluster;
use crate::credential::Credential;
use crate::discovery::{Discovery, discover};
use crate::error::{Code, Error};
use crate::store::{Resource, State, Store, now};
use crate::watch::{Timing, Watcher};

const LISTS: usize = 8;
/// One lost answer is not a lost cluster.
const MISSES: u32 = 3;

#[derive(Debug, Clone, Serialize)]
pub struct Health {
    /// Null until the cluster answered, or failed, for the first time.
    pub connected: Option<bool>,
    /// Unix time of the last answer.
    pub seen_at: Option<u64>,
    pub code: Option<Code>,
    pub error: Option<String>,
}

struct Shared {
    cluster: Cluster,
    store: Arc<Store>,
    timing: Timing,
    kinds: Arc<Notify>,
    health: Mutex<Health>,
    discovery: RwLock<Option<Arc<Discovery>>>,
}

pub struct Session {
    shared: Arc<Shared>,
    task: JoinHandle<()>,
}

impl Drop for Session {
    fn drop(&mut self) {
        self.task.abort();
    }
}

/// Random enough that nobody can guess it.
pub fn random() -> Result<String, Error> {
    let mut bytes = [0u8; 32];
    getrandom::fill(&mut bytes)
        .map_err(|_| Error::new(Code::Busy, "There is no randomness at the moment."))?;
    Ok(bytes.iter().map(|b| format!("{b:02x}")).collect())
}

impl Session {
    pub fn start(cluster: Cluster, timing: Timing) -> Result<Self, Error> {
        let shared = Arc::new(Shared {
            cluster,
            store: Arc::new(Store::new(random()?)),
            timing,
            kinds: Arc::default(),
            health: Mutex::new(Health {
                connected: None,
                seen_at: None,
                code: None,
                error: None,
            }),
            discovery: RwLock::default(),
        });
        let task = tokio::spawn(shared.clone().run());
        Ok(Self { shared, task })
    }

    pub fn cluster(&self) -> &Cluster {
        &self.shared.cluster
    }

    pub fn store(&self) -> &Store {
        &self.shared.store
    }

    pub fn health(&self) -> Health {
        self.shared.health().clone()
    }

    /// The last known offer of the cluster, or a fresh one before the first is known.
    pub async fn discovery(&self) -> Result<Arc<Discovery>, Error> {
        if let Some(known) = self.shared.known() {
            return Ok(known);
        }
        discover(&self.shared.cluster).await.map(Arc::new)
    }

    /// A fresh offer, when the known one does not have what is looked for.
    pub async fn rediscover(&self) -> Result<Arc<Discovery>, Error> {
        let found = discover(&self.shared.cluster).await.map(Arc::new)?;
        self.shared.kinds.notify_one();
        Ok(found)
    }
}

/// Each watcher stops when it leaves this map.
type Watchers = HashMap<Resource, AbortOnDropHandle<()>>;

/// Returns only when the watcher cannot write any more.
async fn stop(task: AbortOnDropHandle<()>) {
    task.abort();
    // It ends with the news that it was aborted.
    let _ = task.await;
}

impl Shared {
    fn health(&self) -> MutexGuard<'_, Health> {
        self.health.lock().unwrap_or_else(|e| e.into_inner())
    }

    fn known(&self) -> Option<Arc<Discovery>> {
        let known = self.discovery.read().unwrap_or_else(|e| e.into_inner());
        known.clone()
    }

    async fn run(self: Arc<Self>) {
        let lists = Arc::new(Semaphore::new(LISTS));
        loop {
            self.until_answer().await;
            let mut watchers = Watchers::new();
            // The watchers stop together with the connection, and start with a complete list.
            tokio::select! {
                () = self.until_lost() => {}
                never = self.keep_watching(&lists, &mut watchers) => match never {},
            }
            for (_, task) in watchers {
                stop(task).await;
            }
            let error = self.health().error.clone();
            for known in self.store.syncs() {
                // A resource that may not be read stays so.
                if known.sync.state != State::Denied {
                    self.store
                        .mark(&known.resource, State::Stale, error.clone());
                }
            }
        }
    }

    /// Any answer counts, also a refusal: it proves that the API server works.
    async fn beat(&self) -> Result<(), Error> {
        let answer = timeout(self.timing.heartbeat.1, self.cluster.stream("/readyz"));
        let result = match answer.await {
            Err(_) => Err(Error::new(
                Code::Unreachable,
                "The cluster does not answer.",
            )),
            Ok(Err(e)) if matches!(e.code, Code::Unreachable | Code::BadCredential) => Err(e),
            Ok(_) => Ok(()),
        };
        if result.is_ok() {
            *self.health() = Health {
                connected: Some(true),
                seen_at: Some(now()),
                code: None,
                error: None,
            };
        }
        result
    }

    fn lost(&self, error: Error) {
        let mut health = self.health();
        health.connected = Some(false);
        health.code = Some(error.code);
        health.error = Some(error.message);
    }

    async fn until_answer(&self) {
        while let Err(error) = self.beat().await {
            let wait = match error.code {
                Code::BadCredential => self.timing.bad_credential,
                _ => self.timing.heartbeat.0,
            };
            self.lost(error);
            sleep(wait).await;
        }
    }

    async fn until_lost(&self) {
        let mut misses = 0;
        loop {
            sleep(self.timing.heartbeat.0).await;
            match self.beat().await {
                Ok(()) => misses = 0,
                Err(error) => {
                    misses += 1;
                    if misses >= MISSES || error.code == Code::BadCredential {
                        return self.lost(error);
                    }
                }
            }
        }
    }

    async fn keep_watching(
        &self,
        lists: &Arc<Semaphore>,
        watchers: &mut Watchers,
    ) -> std::convert::Infallible {
        let mut resync = interval(self.timing.resync);
        resync.set_missed_tick_behavior(MissedTickBehavior::Delay);
        loop {
            tokio::select! {
                _ = resync.tick() => {}
                () = self.kinds.notified() => sleep(self.timing.settle).await,
            }
            let mut wait = self.timing.retry.0;
            let found = loop {
                match discover(&self.cluster).await {
                    Ok(found) => break found,
                    Err(_) => sleep(wait).await,
                }
                wait = (wait * 2).min(self.timing.retry.1);
            };
            self.watch(found, watchers, lists).await;
        }
    }

    /// Starts and stops watchers until they match what the cluster offers.
    async fn watch(&self, found: Discovery, watchers: &mut Watchers, lists: &Arc<Semaphore>) {
        let wanted = found.watched();
        let gone = |r: &Resource| !wanted.contains(r) && !found.is_unknown(r);
        let known = self.store.syncs().into_iter().map(|s| s.resource);
        for resource in known.filter(gone) {
            if let Some(task) = watchers.remove(&resource) {
                stop(task).await;
            }
            self.store.drop_resource(&resource);
        }
        watchers.retain(|_, task| !task.is_finished());
        for resource in wanted {
            if watchers.contains_key(&resource) {
                continue;
            }
            if !self.store.syncs().iter().any(|s| s.resource == resource) {
                self.store.mark(&resource, State::Syncing, None);
            }
            let watcher = Watcher {
                cluster: self.cluster.clone(),
                store: self.store.clone(),
                resource: resource.clone(),
                timing: self.timing,
                lists: lists.clone(),
                kinds: self.kinds.clone(),
            };
            let task = AbortOnDropHandle::new(tokio::spawn(watcher.run()));
            watchers.insert(resource, task);
        }
        *self.discovery.write().unwrap_or_else(|e| e.into_inner()) = Some(Arc::new(found));
    }
}

type Connection = (Arc<Credential>, Arc<Session>);

/// Coolify holds the credentials. This forgets everything when it stops.
#[derive(Default)]
pub struct Registry {
    sessions: RwLock<HashMap<String, Connection>>,
}

impl Registry {
    pub fn get(&self, id: &str) -> Result<Arc<Session>, Error> {
        let sessions = self.sessions.read().unwrap_or_else(|e| e.into_inner());
        let found = sessions.get(id).map(|(_, session)| session.clone());
        found.ok_or_else(|| Error::new(Code::UnknownCluster, "The cluster is not connected."))
    }

    /// Connects a cluster. With the access that it already has, its session goes on. True when it is new.
    pub fn connect(&self, id: &str, credential: Credential) -> Result<bool, Error> {
        let mut sessions = self.sessions.write().unwrap_or_else(|e| e.into_inner());
        if let Some((known, _)) = sessions.get(id)
            && known.same(&credential)
        {
            return Ok(false);
        }
        let session = Session::start(Cluster::new(credential.client()?), Timing::default())?;
        let entry = (Arc::new(credential), Arc::new(session));
        sessions.insert(id.to_owned(), entry);
        Ok(true)
    }

    pub fn disconnect(&self, id: &str) {
        let mut sessions = self.sessions.write().unwrap_or_else(|e| e.into_inner());
        sessions.remove(id);
    }

    #[cfg(test)]
    pub fn insert(&self, id: &str, session: Session) {
        let credential: Credential = serde_json::from_value(
            serde_json::json!({"server": "https://fake.test", "token": "t"}),
        )
        .unwrap();
        self.sessions
            .write()
            .unwrap()
            .insert(id.into(), (Arc::new(credential), Arc::new(session)));
    }
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::cluster::tests::fake;
    use crate::discovery::tests::offer;
    use crate::store::tests::{pod, uids};
    use crate::watch::tests::{fast, until};
    use axum::{
        Json, Router,
        extract::Request,
        http::StatusCode,
        response::{IntoResponse, Response},
    };
    use serde_json::{Value, json};

    /// An API server with one core group and one more group. Tests change it while it runs.
    #[derive(Clone)]
    pub struct Api(Arc<Mutex<Inner>>);

    pub struct Inner {
        /// An answer for everything, such as 503.
        pub down: Option<u16>,
        pub core: Vec<Value>,
        pub extra: Result<Vec<Value>, u16>,
        pub groups: Value,
        pub objects: HashMap<String, Vec<Value>>,
        pub seen: Vec<String>,
        pub watches: tokio::sync::broadcast::Sender<(String, String)>,
    }

    impl Api {
        pub fn new() -> Self {
            let group = json!({"name": "example.com", "preferredVersion": {"version": "v1"}, "versions": [{"version": "v1"}]});
            Self(Arc::new(Mutex::new(Inner {
                down: None,
                core: vec![offer("pods", true), offer("nodes", false)],
                extra: Ok(vec![offer("widgets", true)]),
                groups: json!([group]),
                objects: HashMap::from([
                    ("pods".into(), vec![pod("p", 1)]),
                    ("widgets".into(), vec![pod("w", 1)]),
                ]),
                seen: Vec::new(),
                watches: tokio::sync::broadcast::channel(100).0,
            })))
        }

        pub fn change(&self, change: impl FnOnce(&mut Inner)) {
            change(&mut self.0.lock().unwrap());
        }

        pub fn router(&self) -> Router {
            let api = self.clone();
            Router::new().fallback(move |request: Request| {
                let answer = api.answer(&request);
                async move { answer }
            })
        }

        pub fn session(&self) -> Session {
            Session::start(fake(self.router()), fast()).unwrap()
        }

        fn answer(&self, request: &Request) -> Response {
            let mut inner = self.0.lock().unwrap();
            let path = request.uri().path();
            inner.seen.push(path.to_owned());
            if let Some(code) = inner.down {
                return StatusCode::from_u16(code).unwrap().into_response();
            }
            let status = |code: u16| StatusCode::from_u16(code).unwrap().into_response();
            match path {
                "/readyz" => "ok".into_response(),
                "/version" => Json(json!({"gitVersion": "v1.37.2"})).into_response(),
                "/api" => Json(json!({"versions": ["v1"]})).into_response(),
                "/apis" => Json(json!({"groups": inner.groups})).into_response(),
                "/api/v1" => Json(json!({"resources": inner.core})).into_response(),
                "/apis/example.com/v1" => match &inner.extra {
                    Ok(extra) => Json(json!({"resources": extra})).into_response(),
                    Err(code) => status(*code),
                },
                _ => {
                    let plural = path.rsplit('/').next().unwrap().to_owned();
                    if request.uri().query().unwrap_or("").contains("watch=1") {
                        let events = inner.watches.subscribe();
                        let stream = futures::stream::unfold(
                            (events, plural),
                            |(mut events, plural)| async move {
                                loop {
                                    let (name, line) = events.recv().await.ok()?;
                                    if name == plural {
                                        let chunk = Ok::<_, std::io::Error>(format!("{line}\n"));
                                        return Some((chunk, (events, plural)));
                                    }
                                }
                            },
                        );
                        return axum::body::Body::from_stream(stream).into_response();
                    }
                    let items = inner.objects.get(&plural).cloned().unwrap_or_default();
                    Json(json!({"metadata": {"resourceVersion": "5"}, "items": items}))
                        .into_response()
                }
            }
        }
    }

    pub fn objects(session: &Session) -> Vec<String> {
        let page = session.store().changes("", 0, usize::MAX, usize::MAX);
        let mut all: Vec<String> = uids(&page).into_iter().map(str::to_owned).collect();
        all.sort();
        all
    }

    async fn holds(session: &Session, expected: &[&str]) {
        until(&format!("{expected:?}"), || objects(session) == expected).await;
    }

    fn states(session: &Session) -> Vec<State> {
        session
            .store()
            .syncs()
            .iter()
            .map(|s| s.sync.state)
            .collect()
    }

    async fn all(session: &Session, state: State) {
        until(&format!("all {state:?}"), || {
            let states = states(session);
            !states.is_empty() && states.iter().all(|s| *s == state)
        })
        .await;
    }

    #[tokio::test]
    async fn watches_everything_that_the_cluster_offers() {
        let session = Api::new().session();
        holds(&session, &["p", "w"]).await;
        all(&session, State::Live).await;
        assert_eq!(states(&session).len(), 3);
        assert_eq!(session.health().connected, Some(true));
        assert!(session.health().seen_at.is_some());
        assert_eq!(session.discovery().await.unwrap().version, "v1.37.2");
    }

    #[tokio::test]
    async fn a_lost_cluster_is_stale_and_comes_back_with_a_complete_list() {
        let api = Api::new();
        let session = api.session();
        holds(&session, &["p", "w"]).await;
        api.change(|a| a.down = Some(503));
        until("lost", || session.health().connected == Some(false)).await;
        all(&session, State::Stale).await;
        assert_eq!(objects(&session), ["p", "w"]);
        assert_eq!(session.health().code, Some(Code::Unreachable));
        api.change(|a| {
            a.down = None;
            a.objects.insert("pods".into(), vec![pod("p2", 9)]);
        });
        holds(&session, &["p2", "w"]).await;
        all(&session, State::Live).await;
        assert_eq!(session.health().error, None);
    }

    #[tokio::test]
    async fn a_refused_credential_is_lost_at_once() {
        let api = Api::new();
        let session = api.session();
        holds(&session, &["p", "w"]).await;
        api.change(|a| a.down = Some(401));
        until("lost", || {
            session.health().code == Some(Code::BadCredential)
        })
        .await;
    }

    #[tokio::test]
    async fn a_refused_health_check_is_an_answer() {
        let api = Api::new();
        api.change(|a| a.down = Some(403));
        let session = api.session();
        until("connected", || session.health().connected == Some(true)).await;
    }

    #[tokio::test]
    async fn a_cluster_that_never_answered_tells_why() {
        let api = Api::new();
        api.change(|a| a.down = Some(503));
        let session = api.session();
        until("failed", || session.health().connected == Some(false)).await;
        assert_eq!(session.health().seen_at, None);
        assert!(session.health().error.is_some());
    }

    #[tokio::test]
    async fn follows_kinds_that_come_and_go() {
        let api = Api::new();
        let session = api.session();
        holds(&session, &["p", "w"]).await;
        api.change(|a| {
            a.extra = Ok(vec![offer("gadgets", true)]);
            a.objects.insert("gadgets".into(), vec![pod("g", 1)]);
        });
        session.rediscover().await.unwrap();
        holds(&session, &["g", "p"]).await;
        let plurals: Vec<_> = session
            .store()
            .syncs()
            .into_iter()
            .map(|s| s.resource.plural)
            .collect();
        assert_eq!(plurals, ["nodes", "pods", "gadgets"]);
    }

    #[tokio::test]
    async fn a_group_that_does_not_answer_keeps_its_objects() {
        let api = Api::new();
        let session = api.session();
        holds(&session, &["p", "w"]).await;
        api.change(|a| a.extra = Err(503));
        session.rediscover().await.unwrap();
        until("rediscovered", || {
            session.shared.known().is_some_and(|d| !d.failed.is_empty())
        })
        .await;
        assert_eq!(objects(&session), ["p", "w"]);
    }

    #[tokio::test]
    async fn a_stopped_session_asks_nothing_more() {
        let api = Api::new();
        let session = api.session();
        holds(&session, &["p", "w"]).await;
        drop(session);
        sleep(fast().heartbeat.0).await;
        api.change(|a| a.seen.clear());
        sleep(fast().heartbeat.0 * 5).await;
        api.change(|a| assert!(a.seen.is_empty(), "{:?}", a.seen));
    }

    fn credential(token: &str) -> Credential {
        serde_json::from_value(json!({"server": "https://127.0.0.1:1", "token": token})).unwrap()
    }

    #[tokio::test]
    async fn the_same_access_keeps_the_session_and_another_starts_a_new_one() {
        let registry = Registry::default();
        assert!(registry.connect("1", credential("a")).unwrap());
        let first = registry.get("1").unwrap();
        assert!(!registry.connect("1", credential("a")).unwrap());
        assert!(Arc::ptr_eq(&first, &registry.get("1").unwrap()));
        assert!(registry.connect("1", credential("b")).unwrap());
        let second = registry.get("1").unwrap();
        assert!(!Arc::ptr_eq(&first, &second));
        let epoch = |s: &Session| s.store().changes("", 0, 1, 1).epoch;
        assert_ne!(epoch(&first), epoch(&second));
    }

    #[tokio::test]
    async fn a_wrong_credential_keeps_the_running_session() {
        let registry = Registry::default();
        registry.connect("1", credential("a")).unwrap();
        assert!(registry.connect("1", credential("")).is_err());
        assert!(registry.get("1").is_ok());
    }

    #[tokio::test]
    async fn an_unknown_cluster_must_be_connected_first() {
        let registry = Registry::default();
        let code = |r: &Registry| r.get("1").err().map(|e| e.code);
        assert_eq!(code(&registry), Some(Code::UnknownCluster));
        registry.connect("1", credential("a")).unwrap();
        assert_eq!(code(&registry), None);
        registry.disconnect("1");
        assert_eq!(code(&registry), Some(Code::UnknownCluster));
    }

    #[test]
    fn random_values_differ() {
        assert_ne!(random().unwrap(), random().unwrap());
        assert_eq!(random().unwrap().len(), 64);
    }
}
