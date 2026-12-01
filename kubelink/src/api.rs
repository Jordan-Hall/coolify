//! The private HTTP API for Coolify. Coolify decides who may do what; this only checks that Coolify asks.

use std::sync::Arc;

use axum::extract::{
    DefaultBodyLimit, FromRequest, Path, Query, Request, State, WebSocketUpgrade,
    rejection::JsonRejection,
};
use axum::middleware::{Next, from_fn_with_state};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post, put};
use axum::{Json, Router};
use base64::{Engine, engine::general_purpose::STANDARD};
use serde::{Deserialize, Serialize};
use serde_json::json;
use subtle::ConstantTimeEq;

use crate::cluster::Cluster;
use crate::credential::Credential;
use crate::discovery::{Discovery, discover};
use crate::error::{Code, Error};
use crate::helm::{self, Helm};
use crate::object::{self, Act, Apply, Check, Read};
use crate::session::{Health, Registry, Session};
use crate::store::{Page, ResourceSync};
use crate::stream::{self, Exec, Limits, LogQuery, Places, Ran, Run, Tickets};

const MAX_BODY: usize = 8 * 1024 * 1024;
const MAX_OBJECTS: usize = 5000;
const MAX_PAGE: usize = 8 * 1024 * 1024;

pub struct App {
    token: String,
    limits: Limits,
    helm: Helm,
    pub registry: Registry,
    places: Places,
    tickets: Tickets,
}

impl App {
    pub fn new(token: String, limits: Limits) -> Self {
        Self {
            token,
            limits,
            helm: Helm::default(),
            registry: Registry::default(),
            places: Places::new(limits),
            tickets: Tickets::new(limits),
        }
    }
}

type Shared = State<Arc<App>>;
type Answer<T> = Result<Json<T>, Error>;

pub fn router(app: Arc<App>) -> Router {
    let private = Router::new()
        .route("/v1/probe", post(probe))
        .route(
            "/v1/clusters/{id}",
            put(connect).get(health).delete(disconnect),
        )
        .route("/v1/clusters/{id}/discovery", get(discovery))
        .route("/v1/clusters/{id}/snapshot", get(snapshot))
        .route("/v1/clusters/{id}/access", post(access))
        .route("/v1/clusters/{id}/read", post(read))
        .route("/v1/clusters/{id}/dry-run", post(dry_run))
        .route("/v1/clusters/{id}/apply", post(apply))
        .route("/v1/clusters/{id}/replace", post(replace))
        .route("/v1/clusters/{id}/replace/dry-run", post(dry_replace))
        .route("/v1/clusters/{id}/act", post(act))
        .route("/v1/clusters/{id}/helm/release", post(helm_release))
        .route("/v1/clusters/{id}/helm/upgrade", post(helm_upgrade))
        .route("/v1/clusters/{id}/helm/rollback", post(helm_rollback))
        .route("/v1/clusters/{id}/usage", get(usage))
        .route("/v1/clusters/{id}/log", post(log))
        .route("/v1/clusters/{id}/log/follow", post(follow))
        .route("/v1/clusters/{id}/copy/out", post(copy_out))
        .route("/v1/clusters/{id}/copy/in", post(copy_in))
        .route("/v1/clusters/{id}/exec", post(ticket))
        .route("/v1/clusters/{id}/run", post(run))
        .fallback(async || Error::new(Code::NotFound, "There is no such function."))
        .layer(DefaultBodyLimit::max(MAX_BODY))
        .layer(from_fn_with_state(app.clone(), authorize));
    Router::new()
        .route("/health", get(async || Json(json!({"status": "ok"}))))
        // The ticket is the permission: the terminal server does not have the token.
        .route("/v1/exec/{ticket}", get(terminal))
        .merge(private)
        .with_state(app)
}

async fn authorize(State(app): Shared, request: Request, next: Next) -> Response {
    let header = request
        .headers()
        .get("authorization")
        .and_then(|v| v.to_str().ok());
    let token = header
        .and_then(|h| h.strip_prefix("Bearer "))
        .unwrap_or_default();
    if bool::from(token.as_bytes().ct_eq(app.token.as_bytes())) {
        return next.run(request).await;
    }
    Error::new(Code::Unauthorized, "The token is not valid.").into_response()
}

/// JSON whose mistakes are reported like every other failure.
struct Body<T>(T);

impl<S: Send + Sync, T: serde::de::DeserializeOwned> FromRequest<S> for Body<T> {
    type Rejection = Error;

    async fn from_request(request: Request, state: &S) -> Result<Self, Error> {
        match Json::<T>::from_request(request, state).await {
            Ok(Json(value)) => Ok(Self(value)),
            Err(JsonRejection::BytesRejection(_)) => {
                Err(Error::new(Code::TooLarge, "The request is too large."))
            }
            // The text of the rejection can repeat a value, and a value can be a secret.
            Err(JsonRejection::JsonDataError(_)) => Err(Error::invalid(
                "The request has a wrong, missing or unknown field.",
            )),
            Err(_) => Err(Error::invalid("The request is not valid JSON.")),
        }
    }
}

async fn probe(Body(credential): Body<Credential>) -> Answer<Discovery> {
    Ok(Json(discover(&Cluster::new(credential.client()?)).await?))
}

async fn connect(
    State(app): Shared,
    Path(id): Path<String>,
    Body(credential): Body<Credential>,
) -> Answer<serde_json::Value> {
    if id.len() > 64 || !id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-') {
        return Err(Error::invalid("The id of the cluster is not valid."));
    }
    let started = app.registry.connect(&id, credential)?;
    Ok(Json(json!({"started": started})))
}

async fn disconnect(State(app): Shared, Path(id): Path<String>) -> Answer<serde_json::Value> {
    app.registry.disconnect(&id);
    Ok(Json(json!({})))
}

async fn health(State(app): Shared, Path(id): Path<String>) -> Answer<Health> {
    Ok(Json(app.registry.get(&id)?.health()))
}

async fn discovery(State(app): Shared, Path(id): Path<String>) -> Result<Response, Error> {
    let found = app.registry.get(&id)?.discovery().await?;
    Ok(Json(&*found).into_response())
}

#[derive(Deserialize)]
struct Since {
    #[serde(default)]
    epoch: String,
    #[serde(default)]
    cursor: u64,
    #[serde(default)]
    limit: Option<usize>,
}

#[derive(Serialize)]
struct Snapshot {
    health: Health,
    #[serde(flatten)]
    page: Page,
    resources: Vec<ResourceSync>,
}

async fn snapshot(
    State(app): Shared,
    Path(id): Path<String>,
    Query(since): Query<Since>,
) -> Answer<Snapshot> {
    let session = app.registry.get(&id)?;
    let limit = since.limit.unwrap_or(MAX_OBJECTS).clamp(1, MAX_OBJECTS);
    // The states come first: what is live here is complete in the page that is read after it.
    let (health, resources) = (session.health(), session.store().syncs());
    let page = session
        .store()
        .changes(&since.epoch, since.cursor, limit, MAX_PAGE);
    Ok(Json(Snapshot {
        health,
        page,
        resources,
    }))
}

async fn access(
    State(app): Shared,
    Path(id): Path<String>,
    Body(checks): Body<Vec<Check>>,
) -> Answer<Vec<bool>> {
    let session = app.registry.get(&id)?;
    Ok(Json(object::access(session.cluster(), checks).await?))
}

async fn read(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<Read>,
) -> Answer<serde_json::Value> {
    Ok(Json(object::read(&*session(&app, &id)?, request).await?))
}

fn session(app: &App, id: &str) -> Result<Arc<Session>, Error> {
    app.registry.get(id)
}

async fn dry_run(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<Apply>,
) -> Answer<Vec<object::Applied>> {
    Ok(Json(
        object::apply(&*session(&app, &id)?, request, true).await?,
    ))
}

/// A started write goes on when Coolify stops waiting, so a set is never left half sent by a closed connection.
async fn apply(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<Apply>,
) -> Answer<Vec<object::Applied>> {
    let session = session(&app, &id)?;
    let write = tokio::spawn(async move { object::apply(&session, request, false).await });
    let done = write
        .await
        .map_err(|_| Error::new(Code::Refused, "The write stopped."))?;
    Ok(Json(done?))
}

async fn replace(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<object::Replace>,
) -> Answer<object::Applied> {
    let session = session(&app, &id)?;
    let write = tokio::spawn(async move { object::replace(&session, request, false).await });
    let done = write
        .await
        .map_err(|_| Error::new(Code::Refused, "The write stopped."))?;
    Ok(Json(done?))
}

async fn dry_replace(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<object::Replace>,
) -> Answer<object::Applied> {
    Ok(Json(
        object::replace(&*session(&app, &id)?, request, true).await?,
    ))
}

async fn act(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<Act>,
) -> Answer<object::Receipt> {
    Ok(Json(object::act(&*session(&app, &id)?, request).await?))
}

async fn helm_release(
    State(app): Shared,
    Path(id): Path<String>,
    Body(find): Body<helm::Find>,
) -> Answer<helm::Release> {
    Ok(Json(helm::release(&*session(&app, &id)?, find).await?))
}

async fn helm_upgrade(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<helm::Upgrade>,
) -> Answer<helm::Upgraded> {
    let session = session(&app, &id)?;
    let write = tokio::spawn(async move { app.helm.upgrade(&session, request).await });
    let done = write
        .await
        .map_err(|_| Error::new(Code::Refused, "The write stopped."))?;
    Ok(Json(done?))
}

async fn helm_rollback(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<helm::Rollback>,
) -> Answer<helm::Entry> {
    let session = session(&app, &id)?;
    let write = tokio::spawn(async move { app.helm.rollback(&session, request).await });
    let done = write
        .await
        .map_err(|_| Error::new(Code::Refused, "The write stopped."))?;
    Ok(Json(done?))
}

async fn usage(State(app): Shared, Path(id): Path<String>) -> Answer<object::Usage> {
    Ok(Json(object::usage(session(&app, &id)?).await?))
}

async fn log(
    State(app): Shared,
    Path(id): Path<String>,
    Body(query): Body<LogQuery>,
) -> Answer<stream::LogPage> {
    let session = session(&app, &id)?;
    let _place = app.places.take(&id, &query.container)?;
    Ok(Json(stream::log(&session, query).await?))
}

async fn follow(
    State(app): Shared,
    Path(id): Path<String>,
    Body(query): Body<LogQuery>,
) -> Result<Response, Error> {
    let session = session(&app, &id)?;
    let place = app.places.take(&id, &query.container)?;
    let lines = stream::follow(&session, query, place, app.limits).await?;
    let body = axum::body::Body::from_stream(lines);
    Ok(([("content-type", "application/x-ndjson")], body).into_response())
}

async fn ticket(
    State(app): Shared,
    Path(id): Path<String>,
    Body(exec): Body<Exec>,
) -> Answer<serde_json::Value> {
    let session = session(&app, &id)?;
    let ticket = app.tickets.issue(&id, &session, exec).await?;
    Ok(Json(
        json!({"ticket": ticket, "seconds": app.limits.ticket.as_secs()}),
    ))
}

/// A command that ends: its whole answer comes in one response.
async fn run(State(app): Shared, Path(id): Path<String>, Body(request): Body<Run>) -> Answer<Ran> {
    let session = session(&app, &id)?;
    let _place = app.places.take(&id, &request.container)?;
    Ok(Json(stream::run(&session, request).await?))
}

async fn copy_out(
    State(app): Shared,
    Path(id): Path<String>,
    Body(request): Body<Exec>,
) -> Result<Response, Error> {
    let session = session(&app, &id)?;
    let place = app.places.take(&id, &request.container)?;
    let data = stream::copy_out(&session, request, place, app.limits).await?;
    let body = axum::body::Body::from_stream(stream::framed(data));
    Ok(([("content-type", "application/octet-stream")], body).into_response())
}

/// The body is the input of the command, so the request itself is in a header.
async fn copy_in(State(app): Shared, Path(id): Path<String>, request: Request) -> Answer<Ran> {
    let session = session(&app, &id)?;
    let header = request.headers().get("x-kubelink-request");
    let exec: Exec = header
        .and_then(|value| STANDARD.decode(value.as_bytes()).ok())
        .and_then(|json| serde_json::from_slice(&json).ok())
        .ok_or_else(|| Error::invalid("The request has a wrong, missing or unknown field."))?;
    let _place = app.places.take(&id, &exec.container)?;
    let body = request.into_body().into_data_stream();
    Ok(Json(
        stream::copy_in(&session, exec, body, app.limits).await?,
    ))
}

async fn terminal(
    State(app): Shared,
    Path(name): Path<String>,
    upgrade: WebSocketUpgrade,
) -> Result<Response, Error> {
    let (id, exec) = app.tickets.redeem(&name)?;
    let session = session(&app, &id)?;
    let place = app.places.take(&id, &exec.container)?;
    let process = stream::exec(&session, &exec).await?;
    let limits = app.limits;
    Ok(upgrade
        .max_message_size(64 * 1024)
        .on_upgrade(move |socket| stream::bridge(socket, process, limits, place)))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::session::tests::Api;
    use crate::stream::Container;
    use crate::watch::tests::until;
    use axum::body::Body as Raw;
    use axum::http::{Method, StatusCode};
    use http_body_util::BodyExt;
    use serde_json::Value;
    use tower::ServiceExt;

    const TOKEN: &str = "0123456789abcdef0123456789abcdef";

    fn app() -> Arc<App> {
        Arc::new(App::new(TOKEN.into(), Limits::default()))
    }

    async fn send(
        app: &Arc<App>,
        method: Method,
        path: &str,
        body: &str,
        token: Option<&str>,
    ) -> (StatusCode, Value) {
        let mut request = Request::builder()
            .method(method)
            .uri(path)
            .header("content-type", "application/json");
        if let Some(token) = token {
            request = request.header("authorization", token);
        }
        let request = request.body(Raw::from(body.to_owned())).unwrap();
        let response = router(app.clone()).oneshot(request).await.unwrap();
        let status = response.status();
        let bytes = response.into_body().collect().await.unwrap().to_bytes();
        (status, serde_json::from_slice(&bytes).unwrap_or_default())
    }

    async fn ask(app: &Arc<App>, method: Method, path: &str, body: &str) -> (StatusCode, Value) {
        send(app, method, path, body, Some(&format!("Bearer {TOKEN}"))).await
    }

    const ROUTES: [(Method, &str); 18] = [
        (Method::POST, "/v1/probe"),
        (Method::PUT, "/v1/clusters/1"),
        (Method::GET, "/v1/clusters/1"),
        (Method::DELETE, "/v1/clusters/1"),
        (Method::GET, "/v1/clusters/1/discovery"),
        (Method::GET, "/v1/clusters/1/snapshot"),
        (Method::POST, "/v1/clusters/1/access"),
        (Method::POST, "/v1/clusters/1/read"),
        (Method::POST, "/v1/clusters/1/dry-run"),
        (Method::POST, "/v1/clusters/1/apply"),
        (Method::POST, "/v1/clusters/1/act"),
        (Method::GET, "/v1/clusters/1/usage"),
        (Method::POST, "/v1/clusters/1/log"),
        (Method::POST, "/v1/clusters/1/log/follow"),
        (Method::POST, "/v1/clusters/1/copy/out"),
        (Method::POST, "/v1/clusters/1/copy/in"),
        (Method::POST, "/v1/clusters/1/exec"),
        (Method::POST, "/v1/clusters/1/run"),
    ];

    #[tokio::test]
    async fn every_function_needs_the_token() {
        let app = app();
        let wrong = format!("Bearer {}", TOKEN.replace('f', "e"));
        let short = format!("Bearer {}", &TOKEN[1..]);
        let basic = format!("Basic {TOKEN}");
        for (method, path) in ROUTES.into_iter().chain([(Method::GET, "/v1/unknown")]) {
            for token in [
                None,
                Some(wrong.as_str()),
                Some(&short),
                Some(&basic),
                Some(TOKEN),
                Some("Bearer "),
            ] {
                let (status, body) = send(&app, method.clone(), path, "{}", token).await;
                assert_eq!(status, StatusCode::UNAUTHORIZED, "{path}");
                assert_eq!(body["error"]["code"], "unauthorized");
            }
        }
    }

    #[tokio::test]
    async fn every_function_exists() {
        for (method, path) in ROUTES {
            let (status, body) = ask(&app(), method, path, "{}").await;
            assert_ne!(
                body["error"]["message"], "There is no such function.",
                "{path}"
            );
            assert_ne!(status, StatusCode::METHOD_NOT_ALLOWED, "{path}");
        }
        assert_eq!(
            ask(&app(), Method::GET, "/v1/unknown", "").await.0,
            StatusCode::NOT_FOUND
        );
    }

    #[tokio::test]
    async fn its_health_is_public_and_says_nothing() {
        let (status, body) = send(&app(), Method::GET, "/health", "", None).await;
        assert_eq!((status, body), (StatusCode::OK, json!({"status": "ok"})));
    }

    #[tokio::test]
    async fn asks_coolify_to_connect_an_unknown_cluster() {
        let (status, body) = ask(&app(), Method::GET, "/v1/clusters/1/snapshot", "").await;
        assert_eq!(status, StatusCode::PRECONDITION_REQUIRED);
        assert_eq!(body["error"]["code"], "unknown_cluster");
    }

    #[tokio::test]
    async fn connects_and_disconnects() {
        let app = app();
        let credential = json!({"server": "https://127.0.0.1:1", "token": "x"}).to_string();
        let connect = || ask(&app, Method::PUT, "/v1/clusters/abc-1", &credential);
        assert_eq!(connect().await, (StatusCode::OK, json!({"started": true})));
        assert_eq!(connect().await.1, json!({"started": false}));
        assert_eq!(
            ask(&app, Method::GET, "/v1/clusters/abc-1", "").await.0,
            StatusCode::OK
        );
        assert_eq!(
            ask(&app, Method::DELETE, "/v1/clusters/abc-1", "").await.0,
            StatusCode::OK
        );
        assert_eq!(
            ask(&app, Method::GET, "/v1/clusters/abc-1", "").await.0,
            StatusCode::PRECONDITION_REQUIRED
        );
    }

    #[tokio::test]
    async fn refuses_a_wrong_id_and_never_repeats_a_secret() {
        let app = app();
        let credential = json!({"server": "https://127.0.0.1:1", "token": "x"}).to_string();
        for id in ["a%20b", "a%2Fb", &"x".repeat(65)] {
            let (status, _) = ask(
                &app,
                Method::PUT,
                &format!("/v1/clusters/{id}"),
                &credential,
            )
            .await;
            assert_eq!(status, StatusCode::UNPROCESSABLE_ENTITY, "{id}");
        }
        for body in [
            r#"{"server": "https://a.test", "token": ["hidden"]}"#,
            r#"{"exec": "hidden"}"#,
            "hidden",
        ] {
            let (status, answer) = ask(&app, Method::PUT, "/v1/clusters/1", body).await;
            assert_eq!(status, StatusCode::UNPROCESSABLE_ENTITY);
            assert!(
                !answer.to_string().contains("hidden") && answer["error"]["code"] == "invalid",
                "{answer}"
            );
        }
    }

    #[tokio::test]
    async fn refuses_a_request_that_is_too_large() {
        let body = format!("\"{}\"", "x".repeat(MAX_BODY));
        let (status, answer) = ask(&app(), Method::POST, "/v1/clusters/1/apply", &body).await;
        assert_eq!(status, StatusCode::PAYLOAD_TOO_LARGE);
        assert_eq!(answer["error"]["code"], "too_large");
    }

    async fn connected() -> Arc<App> {
        let app = app();
        app.registry.insert("1", Api::new().session());
        let session = app.registry.get("1").unwrap();
        until("live", || {
            session.store().syncs().len() == 3
                && session
                    .store()
                    .syncs()
                    .iter()
                    .all(|s| s.sync.seen_at.is_some())
        })
        .await;
        app
    }

    #[tokio::test]
    async fn refuses_a_bad_run_and_never_repeats_it() {
        let app = connected().await;
        let body = |change: Value| {
            let mut value = json!({"namespace": "n", "pod": "p", "uid": "u1", "container": "c", "command": ["secret-command"]});
            for (key, new) in change.as_object().unwrap() {
                value[key] = new.clone();
            }
            value.to_string()
        };
        let too_large = json!({"input": "A".repeat(2 * 1024 * 1024)});
        for (change, status, code) in [
            (
                json!({"command": []}),
                StatusCode::UNPROCESSABLE_ENTITY,
                "invalid",
            ),
            (
                json!({"input": "secret-input!"}),
                StatusCode::UNPROCESSABLE_ENTITY,
                "invalid",
            ),
            (too_large, StatusCode::PAYLOAD_TOO_LARGE, "too_large"),
        ] {
            let (got, answer) = ask(&app, Method::POST, "/v1/clusters/1/run", &body(change)).await;
            assert_eq!((got, &answer["error"]["code"]), (status, &json!(code)));
            assert!(!answer.to_string().contains("secret"), "{answer}");
        }
    }

    #[tokio::test]
    async fn a_run_in_another_pod_is_a_conflict_and_frees_its_place() {
        let app = connected().await;
        let request = r#"{"namespace": "n", "pod": "p", "uid": "u1", "container": "c", "command": ["cat"], "input": "aGk="}"#;
        for _ in 0..2 {
            let (status, answer) = ask(&app, Method::POST, "/v1/clusters/1/run", request).await;
            assert_eq!(status, StatusCode::CONFLICT);
            assert_eq!(answer["error"]["code"], "conflict");
        }
        assert!(
            app.places
                .take(
                    "1",
                    &Container {
                        namespace: "n".into(),
                        pod: "p".into(),
                        uid: "u".into(),
                        container: "c".into(),
                        holder: String::new()
                    }
                )
                .is_ok()
        );
    }

    #[tokio::test]
    async fn gives_the_objects_in_pages() {
        let app = connected().await;
        let (_, first) = ask(&app, Method::GET, "/v1/clusters/1/snapshot?limit=1", "").await;
        assert_eq!(
            (&first["full"], &first["more"]),
            (&json!(true), &json!(true))
        );
        assert_eq!(first["health"]["connected"], true);
        assert_eq!(first["resources"].as_array().unwrap().len(), 3);
        assert_eq!(first["resources"][0]["state"], "live");
        let next = format!(
            "/v1/clusters/1/snapshot?epoch={}&cursor={}",
            first["epoch"].as_str().unwrap(),
            first["cursor"]
        );
        let (_, second) = ask(&app, Method::GET, &next, "").await;
        assert_eq!(
            (&second["full"], &second["more"]),
            (&json!(false), &json!(false))
        );
        assert_eq!(second["objects"].as_array().unwrap().len(), 1);
    }

    #[tokio::test]
    async fn gives_the_offer_of_the_cluster() {
        let (status, body) = ask(
            &connected().await,
            Method::GET,
            "/v1/clusters/1/discovery",
            "",
        )
        .await;
        assert_eq!(status, StatusCode::OK);
        assert_eq!(body["version"], "v1.37.2");
        assert_eq!(body["resources"][0]["plural"], "pods");
    }

    #[tokio::test]
    async fn a_terminal_needs_a_ticket() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let address = listener.local_addr().unwrap();
        tokio::spawn(axum::serve(listener, router(app())).into_future());
        let mut stream = tokio::net::TcpStream::connect(address).await.unwrap();
        let request = "GET /v1/exec/guess HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, close\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n";
        stream.write_all(request.as_bytes()).await.unwrap();
        let mut answer = [0; 12];
        stream.read_exact(&mut answer).await.unwrap();
        assert_eq!(&answer, b"HTTP/1.1 401");
    }
}
