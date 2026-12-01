//! Logs and terminals, with limits on how many run, how long, and what they keep in memory.

use std::collections::{HashMap, VecDeque};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use axum::body::Bytes;
use axum::extract::ws::{CloseFrame, Message, WebSocket};
use futures::{SinkExt, Stream, StreamExt};
use k8s_openapi::api::core::v1::Pod;
use k8s_openapi::jiff::Timestamp;
use kube::Api;
use kube::api::{AttachParams, AttachedProcess, TerminalSize};
use serde::{Deserialize, Serialize};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::sync::{OwnedSemaphorePermit, Semaphore};
use tokio::time::{Instant, interval, timeout};

use crate::error::{Code, Error};
use crate::object::Target;
use crate::session::{Session, random};
use crate::store::Resource;
use crate::watch::{encode, lines};

const MAX_LOG: usize = 1024 * 1024;
const MAX_LINE: usize = 512 * 1024;
const MAX_TAIL: u32 = 10_000;
/// A container that writes more than this during one read does not keep kubelink busy.
const MAX_READ: usize = 64 * 1024 * 1024;
const BUFFER: usize = 64 * 1024;

#[derive(Debug, Clone, Copy)]
pub struct Limits {
    pub streams: usize,
    pub per_cluster: usize,
    /// The longest life of a followed log.
    pub follow: Duration,
    /// A terminal without any input or output ends.
    pub idle: Duration,
    /// The time in which a ticket must be used.
    pub ticket: Duration,
    pub tickets: usize,
}

impl Default for Limits {
    fn default() -> Self {
        Self {
            streams: 256,
            per_cluster: 64,
            follow: Duration::from_secs(3600),
            idle: Duration::from_secs(1800),
            ticket: Duration::from_secs(30),
            tickets: 1000,
        }
    }
}

/// The places for open streams, over all clusters and for each of them.
pub struct Places {
    limits: Limits,
    all: Arc<Semaphore>,
    clusters: Mutex<HashMap<String, Arc<Semaphore>>>,
}

/// The stream keeps it as long as it is open.
pub struct Place {
    _all: OwnedSemaphorePermit,
    _cluster: OwnedSemaphorePermit,
}

impl Places {
    pub fn new(limits: Limits) -> Self {
        Self {
            limits,
            all: Arc::new(Semaphore::new(limits.streams)),
            clusters: Mutex::default(),
        }
    }

    pub fn take(&self, cluster: &str) -> Result<Place, Error> {
        let busy = |_| Error::new(Code::Busy, "Too many logs and terminals are open.");
        let mut clusters = self.clusters.lock().unwrap_or_else(|e| e.into_inner());
        let limit = self.limits.per_cluster;
        // Only clusters with open streams stay.
        clusters.retain(|_, places| places.available_permits() < limit);
        let places = clusters
            .entry(cluster.to_owned())
            .or_insert_with(|| Arc::new(Semaphore::new(limit)))
            .clone();
        Ok(Place {
            _cluster: places.try_acquire_owned().map_err(busy)?,
            _all: self.all.clone().try_acquire_owned().map_err(busy)?,
        })
    }
}

/// A container of the pod that the person saw.
#[derive(Debug, Clone, Deserialize)]
pub struct Container {
    pub namespace: String,
    pub pod: String,
    pub uid: String,
    pub container: String,
}

impl Container {
    fn path(&self) -> Result<String, Error> {
        let target = Target {
            api_version: "v1".into(),
            kind: "Pod".into(),
            namespace: Some(self.namespace.clone()),
            name: self.pod.clone(),
        };
        target.path(&pods())
    }

    /// Names are used again, for example in a StatefulSet, so the uid decides.
    async fn verify(&self, session: &Session) -> Result<(), Error> {
        let pod = session.cluster().get(&self.path()?).await?;
        if pod["metadata"]["uid"].as_str() != Some(self.uid.as_str()) {
            return Err(Error::new(Code::Conflict, "Another pod has this name now."));
        }
        Ok(())
    }
}

fn pods() -> Resource {
    Resource {
        group: String::new(),
        version: "v1".into(),
        plural: "pods".into(),
        kind: "Pod".into(),
        namespaced: true,
    }
}

#[derive(Debug, Deserialize)]
pub struct LogQuery {
    #[serde(flatten)]
    pub container: Container,
    /// The number of lines from the end.
    #[serde(default)]
    pub tail: Option<u32>,
    /// Only lines after this time, as it stands before a line.
    #[serde(default)]
    pub after: Option<String>,
    /// The log of the container before its last restart.
    #[serde(default)]
    pub previous: bool,
}

#[derive(Debug, Serialize, PartialEq)]
pub struct Line {
    pub time: String,
    pub text: String,
}

#[derive(Debug, Serialize)]
pub struct LogPage {
    pub lines: Vec<Line>,
    /// True when earlier lines did not fit.
    pub truncated: bool,
}

impl LogQuery {
    fn after(&self) -> Result<Option<Timestamp>, Error> {
        let parse = |t: &String| {
            t.parse()
                .map_err(|_| Error::invalid("The time of the log is not valid."))
        };
        self.after.as_ref().map(parse).transpose()
    }

    fn path(&self, follow: bool) -> Result<String, Error> {
        let tail = self.tail.unwrap_or(MAX_TAIL).min(MAX_TAIL);
        let mut path = format!(
            "{}/log?timestamps=true&container={}&tailLines={tail}",
            self.container.path()?,
            encode(&self.container.container),
        );
        if let Some(after) = self.after()? {
            // The API server knows whole seconds only.
            let second = Timestamp::from_second(after.as_second())
                .map_err(|_| Error::invalid("The time of the log is not valid."))?;
            path += &format!("&sinceTime={}", encode(&second.to_string()));
        }
        if self.previous {
            path += "&previous=true";
        }
        if follow {
            path += "&follow=true";
        }
        Ok(path)
    }
}

fn line(bytes: &[u8]) -> Line {
    let all = String::from_utf8_lossy(bytes);
    match all.split_once(' ') {
        Some((time, text)) if time.parse::<Timestamp>().is_ok() => Line {
            time: time.to_owned(),
            text: text.to_owned(),
        },
        _ => Line {
            time: String::new(),
            text: all.into_owned(),
        },
    }
}

fn is_new(line: &Line, after: Option<Timestamp>) -> bool {
    match (after, line.time.parse::<Timestamp>()) {
        (Some(after), Ok(time)) => time > after,
        _ => true,
    }
}

/// The lines of a log, with the place that they take.
async fn open(
    session: &Session,
    query: &LogQuery,
    follow: bool,
) -> Result<impl Stream<Item = Result<Line, Error>> + use<>, Error> {
    query.container.verify(session).await?;
    let after = query.after()?;
    let response = session.cluster().stream(&query.path(follow)?).await?;
    let lines = lines(response.into_body(), MAX_LINE).map(|l| l.map(|l| line(&l)));
    Ok(lines.filter(move |l| {
        let keep = l.as_ref().map_or(true, |l| is_new(l, after));
        std::future::ready(keep)
    }))
}

pub async fn log(session: &Session, query: LogQuery) -> Result<LogPage, Error> {
    let mut source = std::pin::pin!(open(session, &query, false).await?);
    let (mut kept, mut size, mut read, mut truncated) = (VecDeque::new(), 0, 0, false);
    let all = async {
        while let Some(line) = source.next().await {
            let line = match line {
                Ok(line) => line,
                // What was read until here is still the log.
                Err(_) if !kept.is_empty() => {
                    truncated = true;
                    break;
                }
                Err(e) => return Err(e),
            };
            let length = line.time.len() + line.text.len() + 1;
            (size, read) = (size + length, read + length);
            kept.push_back(line);
            while size > MAX_LOG && kept.len() > 1 {
                if let Some(old) = kept.pop_front() {
                    size -= old.time.len() + old.text.len() + 1;
                }
                truncated = true;
            }
            if read > MAX_READ {
                truncated = true;
                break;
            }
        }
        Ok(())
    };
    let ended = timeout(Duration::from_secs(30), all).await;
    match ended {
        Ok(ended) => ended?,
        Err(_) => truncated = true,
    }
    Ok(LogPage {
        lines: kept.into(),
        truncated,
    })
}

/// New lines as they come, each as one JSON line. The reader sets the pace.
pub async fn follow(
    session: &Session,
    query: LogQuery,
    place: Place,
    limits: Limits,
) -> Result<impl Stream<Item = Result<String, std::io::Error>> + use<>, Error> {
    let source = open(session, &query, true).await?;
    let lines = source.map(move |line| {
        let _open = &place;
        let line = line.map_err(|e| std::io::Error::other(e.message))?;
        Ok(format!("{}\n", serde_json::to_string(&line)?))
    });
    Ok(lines.take_until(tokio::time::sleep(limits.follow)))
}

#[derive(Debug, Clone, Deserialize)]
pub struct Exec {
    #[serde(flatten)]
    pub container: Container,
    pub command: Vec<String>,
}

struct Ticket {
    cluster: String,
    exec: Exec,
    until: Instant,
}

/// One-time permissions for a terminal. Coolify decides who gets one, and the terminal server uses it.
pub struct Tickets {
    limits: Limits,
    open: Mutex<HashMap<String, Ticket>>,
}

impl Tickets {
    pub fn new(limits: Limits) -> Self {
        Self {
            limits,
            open: Mutex::default(),
        }
    }

    pub async fn issue(
        &self,
        cluster: &str,
        session: &Session,
        exec: Exec,
    ) -> Result<String, Error> {
        if exec.command.is_empty() || exec.command.iter().map(String::len).sum::<usize>() > BUFFER {
            return Err(Error::invalid("The command is empty or too long."));
        }
        exec.container.verify(session).await?;
        let name = random()?;
        let now = Instant::now();
        let mut open = self.open.lock().unwrap_or_else(|e| e.into_inner());
        open.retain(|_, ticket| ticket.until > now);
        if open.len() >= self.limits.tickets {
            return Err(Error::new(Code::Busy, "Too many terminals are starting."));
        }
        let ticket = Ticket {
            cluster: cluster.to_owned(),
            exec,
            until: now + self.limits.ticket,
        };
        open.insert(name.clone(), ticket);
        Ok(name)
    }

    /// The cluster and the command of a ticket, once.
    pub fn redeem(&self, name: &str) -> Result<(String, Exec), Error> {
        let mut open = self.open.lock().unwrap_or_else(|e| e.into_inner());
        open.remove(name)
            .filter(|ticket| ticket.until > Instant::now())
            .map(|ticket| (ticket.cluster, ticket.exec))
            .ok_or_else(|| Error::new(Code::Unauthorized, "The ticket is not valid any more."))
    }
}

/// Starts the command of a ticket.
pub async fn exec(session: &Session, exec: &Exec) -> Result<AttachedProcess, Error> {
    exec.container.verify(session).await?;
    let Container {
        namespace,
        pod,
        container,
        ..
    } = &exec.container;
    let client = session.cluster().client().clone();
    let api: Api<Pod> = Api::namespaced(client, namespace);
    let how = AttachParams {
        container: Some(container.clone()),
        stdin: true,
        stdout: true,
        stderr: false,
        tty: true,
        max_stdin_buf_size: Some(BUFFER),
        max_stdout_buf_size: Some(BUFFER),
        max_stderr_buf_size: None,
    };
    let start = api.exec(pod, exec.command.clone(), &how);
    match timeout(Duration::from_secs(30), start).await {
        Err(_) => Err(Error::new(
            Code::Unreachable,
            "The terminal did not start in time.",
        )),
        Ok(Err(kube::Error::UpgradeConnection(
            kube::client::UpgradeConnectionError::ProtocolSwitch(status),
        ))) => Err(crate::cluster::failure(status.as_u16(), b"")),
        Ok(started) => Ok(started?),
    }
}

/// What the terminal sends as text. Its input is binary.
#[derive(Debug, Deserialize, PartialEq)]
#[serde(rename_all = "snake_case", deny_unknown_fields)]
pub enum Control {
    Resize { cols: u16, rows: u16 },
}

/// Connects a terminal with a running command until one of them ends.
pub async fn bridge(socket: WebSocket, mut process: AttachedProcess, limits: Limits, place: Place) {
    let _open = place;
    let (Some(mut input), Some(mut output)) = (process.stdin(), process.stdout()) else {
        return;
    };
    let (mut resize, status) = (process.terminal_size(), process.take_status());
    let (mut to_person, mut from_person) = socket.split();
    let mut buffer = vec![0; BUFFER];
    let mut ping = interval(Duration::from_secs(30));
    let mut active = Instant::now();
    let reason = loop {
        tokio::select! {
            read = output.read(&mut buffer) => match read {
                Ok(0) | Err(_) => break None,
                Ok(length) => {
                    active = Instant::now();
                    let data = Bytes::copy_from_slice(&buffer[..length]);
                    if to_person.send(Message::Binary(data)).await.is_err() {
                        break Some("closed");
                    }
                }
            },
            message = from_person.next() => match message {
                Some(Ok(Message::Binary(data))) => {
                    active = Instant::now();
                    if input.write_all(&data).await.is_err() {
                        break None;
                    }
                }
                Some(Ok(Message::Text(text))) => match serde_json::from_str(&text) {
                    Ok(Control::Resize { cols, rows }) => {
                        if let Some(resize) = &mut resize {
                            // The command ended. Reading its output tells so.
                            let _ = resize.send(TerminalSize { width: cols, height: rows }).await;
                        }
                    }
                    Err(_) => break Some("invalid"),
                },
                Some(Ok(Message::Ping(_) | Message::Pong(_))) => {}
                Some(Ok(Message::Close(_)) | Err(_)) | None => break Some("closed"),
            },
            _ = ping.tick() => {
                if active.elapsed() >= limits.idle {
                    break Some("idle");
                }
                if to_person.send(Message::Ping(Bytes::new())).await.is_err() {
                    break Some("closed");
                }
            }
        }
    };
    if reason.is_none() {
        let ended = async {
            match status {
                Some(status) => status.await,
                None => None,
            }
        };
        let status = timeout(Duration::from_secs(5), ended).await.ok().flatten();
        let code = status.map_or(-1, exit_code);
        let text = serde_json::json!({"exit": code}).to_string();
        let _ = to_person.send(Message::Text(text.into())).await;
    }
    let close = CloseFrame {
        code: if reason == Some("invalid") {
            1008
        } else {
            1000
        },
        reason: reason.unwrap_or("ended").into(),
    };
    let _ = to_person.send(Message::Close(Some(close))).await;
    process.abort();
}

fn exit_code(status: k8s_openapi::apimachinery::pkg::apis::meta::v1::Status) -> i32 {
    if status.status.as_deref() == Some("Success") {
        return 0;
    }
    let causes = status.details.and_then(|d| d.causes).unwrap_or_default();
    let code = causes
        .iter()
        .find(|c| c.reason.as_deref() == Some("ExitCode"));
    code.and_then(|c| c.message.as_deref()?.parse().ok())
        .unwrap_or(-1)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::cluster::tests::fake;
    use crate::watch::tests::fast;
    use axum::{Json, Router, extract::Request, response::IntoResponse};
    use serde_json::json;

    fn session(log: impl Fn(&str) -> String + Clone + Send + Sync + 'static) -> Session {
        let handle = move |request: Request| {
            let log = log.clone();
            async move {
                match request.uri().path() {
                    "/api/v1/namespaces/n/pods/p" => {
                        Json(json!({"metadata": {"uid": "u1"}})).into_response()
                    }
                    "/api/v1/namespaces/n/pods/p/log" => {
                        log(request.uri().query().unwrap()).into_response()
                    }
                    _ => Json(json!({})).into_response(),
                }
            }
        };
        Session::start(fake(Router::new().fallback(handle)), fast()).unwrap()
    }

    fn query(change: serde_json::Value) -> LogQuery {
        let mut value = json!({"namespace": "n", "pod": "p", "uid": "u1", "container": "c"});
        for (key, new) in change.as_object().unwrap() {
            value[key] = new.clone();
        }
        serde_json::from_value(value).unwrap()
    }

    const TWO: &str = "2026-12-01T10:00:00.5Z one two\n2026-12-01T10:00:00.50001Z\u{20}\n";

    #[tokio::test]
    async fn reads_lines_with_their_time() {
        let page = log(&session(|_| TWO.into()), query(json!({})))
            .await
            .unwrap();
        let line = |time: &str, text: &str| Line {
            time: time.into(),
            text: text.into(),
        };
        assert_eq!(
            page.lines,
            [
                line("2026-12-01T10:00:00.5Z", "one two"),
                line("2026-12-01T10:00:00.50001Z", "")
            ]
        );
        assert!(!page.truncated);
    }

    #[tokio::test]
    async fn reads_only_the_lines_after_a_time() {
        let asked = |q: &str| {
            assert!(q.contains("sinceTime=2026-12-01T10%3A00%3A00Z"), "{q}");
            TWO.to_owned()
        };
        let page = log(
            &session(asked),
            query(json!({"after": "2026-12-01T10:00:00.5Z"})),
        )
        .await
        .unwrap();
        assert_eq!(page.lines.len(), 1);
        assert_eq!(page.lines[0].time, "2026-12-01T10:00:00.50001Z");
    }

    #[tokio::test]
    async fn asks_for_what_was_wanted_within_the_limits() {
        let path = |change| query(change).path(false).unwrap();
        assert!(path(json!({"tail": 5})).ends_with("container=c&tailLines=5"));
        assert!(path(json!({"tail": 4_000_000})).ends_with("tailLines=10000"));
        assert!(path(json!({})).ends_with("tailLines=10000"));
        assert!(path(json!({"previous": true})).ends_with("&previous=true"));
        assert!(
            path(json!({"container": "a&follow=true"})).contains("container=a%26follow%3Dtrue&")
        );
        assert!(
            query(json!({}))
                .path(true)
                .unwrap()
                .ends_with("&follow=true")
        );
        for bad in [
            json!({"after": "yesterday"}),
            json!({"pod": "../x"}),
            json!({"namespace": ".."}),
        ] {
            assert_eq!(query(bad).path(false).unwrap_err().code, Code::Invalid);
        }
    }

    #[tokio::test]
    async fn keeps_the_newest_lines_of_a_long_log() {
        let long = |_: &str| {
            (0..3000)
                .map(|i| format!("{i} {}\n", "x".repeat(1000)))
                .collect()
        };
        let page = log(&session(long), query(json!({}))).await.unwrap();
        assert!(page.truncated);
        assert!(page.lines.last().unwrap().text.starts_with("2999 "));
        let size: usize = page.lines.iter().map(|l| l.text.len()).sum();
        assert!(size <= MAX_LOG && size > MAX_LOG / 2, "{size}");
    }

    #[tokio::test]
    async fn refuses_a_pod_that_took_the_name() {
        let session = session(|_| TWO.into());
        let error = log(&session, query(json!({"uid": "u0"})))
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Conflict);
        let exec = Exec {
            container: query(json!({"uid": "u0"})).container,
            command: vec!["sh".into()],
        };
        let tickets = Tickets::new(Limits::default());
        assert_eq!(
            tickets.issue("1", &session, exec).await.unwrap_err().code,
            Code::Conflict
        );
    }

    #[tokio::test]
    async fn follows_a_log_and_gives_its_place_back() {
        let limits = Limits {
            per_cluster: 1,
            ..Limits::default()
        };
        let places = Places::new(limits);
        let session = session(|_| TWO.into());
        let place = places.take("1").unwrap();
        let lines = follow(&session, query(json!({})), place, limits)
            .await
            .unwrap();
        assert!(places.take("1").is_err());
        let all: Vec<_> = lines.map(Result::unwrap).collect().await;
        assert_eq!(
            all[0],
            "{\"time\":\"2026-12-01T10:00:00.5Z\",\"text\":\"one two\"}\n"
        );
        assert_eq!(all.len(), 2);
        assert!(places.take("1").is_ok());
    }

    #[tokio::test]
    async fn a_followed_log_ends_after_its_time() {
        let limits = Limits {
            follow: Duration::from_millis(20),
            ..Limits::default()
        };
        let handle = async |request: Request| {
            if request.uri().path().ends_with("/log") {
                let never = futures::stream::pending::<Result<String, std::io::Error>>();
                return axum::body::Body::from_stream(never).into_response();
            }
            Json(json!({"metadata": {"uid": "u1"}})).into_response()
        };
        let session = Session::start(fake(Router::new().fallback(handle)), fast()).unwrap();
        let place = Places::new(limits).take("1").unwrap();
        let lines = follow(&session, query(json!({})), place, limits)
            .await
            .unwrap();
        let all = timeout(Duration::from_secs(5), lines.collect::<Vec<_>>())
            .await
            .unwrap();
        assert!(all.is_empty());
    }

    #[test]
    fn one_cluster_cannot_take_every_place() {
        let places = Places::new(Limits {
            streams: 3,
            per_cluster: 2,
            ..Limits::default()
        });
        let first = [places.take("a").unwrap(), places.take("a").unwrap()];
        assert_eq!(places.take("a").err().unwrap().code, Code::Busy);
        let _other = places.take("b").unwrap();
        assert_eq!(places.take("b").err().unwrap().code, Code::Busy);
        drop(first);
        let _again = [places.take("a").unwrap(), places.take("a").unwrap()];
    }

    fn command() -> Exec {
        Exec {
            container: query(json!({})).container,
            command: vec!["sh".into()],
        }
    }

    #[tokio::test]
    async fn a_ticket_works_once_and_for_its_command_only() {
        let (session, tickets) = (session(|_| TWO.into()), Tickets::new(Limits::default()));
        let name = tickets.issue("7", &session, command()).await.unwrap();
        assert_eq!(name.len(), 64);
        let (cluster, exec) = tickets.redeem(&name).unwrap();
        assert_eq!((cluster.as_str(), exec.command[0].as_str()), ("7", "sh"));
        assert_eq!(tickets.redeem(&name).unwrap_err().code, Code::Unauthorized);
        assert_eq!(tickets.redeem("").unwrap_err().code, Code::Unauthorized);
    }

    #[tokio::test]
    async fn a_late_ticket_is_refused_and_frees_its_place() {
        let limits = Limits {
            ticket: Duration::from_millis(5),
            tickets: 1,
            ..Limits::default()
        };
        let (session, tickets) = (session(|_| TWO.into()), Tickets::new(limits));
        let name = tickets.issue("7", &session, command()).await.unwrap();
        assert_eq!(
            tickets
                .issue("7", &session, command())
                .await
                .unwrap_err()
                .code,
            Code::Busy
        );
        tokio::time::sleep(Duration::from_millis(10)).await;
        assert!(tickets.redeem(&name).is_err());
        assert!(tickets.issue("7", &session, command()).await.is_ok());
    }

    #[tokio::test]
    async fn a_command_must_be_there_and_short() {
        let (session, tickets) = (session(|_| TWO.into()), Tickets::new(Limits::default()));
        for command_line in [vec![], vec!["x".repeat(BUFFER + 1)]] {
            let exec = Exec {
                command: command_line,
                ..command()
            };
            assert_eq!(
                tickets.issue("7", &session, exec).await.unwrap_err().code,
                Code::Invalid
            );
        }
    }

    #[test]
    fn understands_only_a_resize() {
        let parse = |t: &str| serde_json::from_str::<Control>(t);
        assert_eq!(
            parse(r#"{"resize":{"cols":80,"rows":24}}"#).unwrap(),
            Control::Resize { cols: 80, rows: 24 }
        );
        for bad in [
            "{}",
            "x",
            r#"{"resize":{"cols":-1,"rows":1}}"#,
            r#"{"kill":{}}"#,
        ] {
            assert!(parse(bad).is_err(), "{bad}");
        }
    }

    #[test]
    fn reads_the_exit_code() {
        let code = |v| exit_code(serde_json::from_value(v).unwrap());
        assert_eq!(code(json!({"status": "Success"})), 0);
        let failed = json!({"status": "Failure", "details": {"causes": [{"reason": "ExitCode", "message": "130"}]}});
        assert_eq!(code(failed), 130);
        assert_eq!(code(json!({"status": "Failure"})), -1);
    }
}
