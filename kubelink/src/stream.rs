//! Logs and terminals, with limits on how many run, how long, and what they keep in memory.

use std::collections::{HashMap, VecDeque};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use axum::body::Bytes;
use axum::extract::ws::{CloseFrame, Message, WebSocket};
use base64::{Engine, engine::general_purpose::STANDARD};
use futures::{SinkExt, Stream, StreamExt};
use k8s_openapi::api::core::v1::Pod;
use k8s_openapi::apimachinery::pkg::apis::meta::v1::Status;
use k8s_openapi::jiff::Timestamp;
use kube::Api;
use kube::api::{AttachParams, AttachedProcess, TerminalSize};
use serde::{Deserialize, Serialize};
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};
use tokio::sync::{OwnedSemaphorePermit, Semaphore, TryAcquireError};
use tokio::time::{Instant, interval, timeout, timeout_at};

use crate::error::{Code, Error};
use crate::object::Target;
use crate::session::{Session, random};
use crate::store::Resource;
use crate::watch::{encode, lines};

const MAX_LOG: usize = 5 * 1024 * 1024;
const MAX_LINE: usize = 512 * 1024;
const MAX_TAIL: u32 = 50_000;
/// A container that writes more than this during one read does not keep kubelink busy.
const MAX_READ: usize = 64 * 1024 * 1024;
const BUFFER: usize = 64 * 1024;
/// What a command that runs without a person may get as input and give back.
const MAX_INPUT: usize = 1024 * 1024;
const MAX_OUTPUT: usize = 4 * 1024 * 1024;
const MAX_ERROR: usize = 64 * 1024;
/// The largest file or archive that a copy moves.
const MAX_COPY: u64 = 1024 * 1024 * 1024;
const RUN_TIME: Duration = Duration::from_secs(60);
/// The longest that a command may ask for.
const MAX_RUN_TIME: u64 = 36_000;
/// The time that the exit status may take after the output ended.
const STATUS_TIME: Duration = Duration::from_secs(5);

#[derive(Debug, Clone, Copy)]
pub struct Limits {
    pub streams: usize,
    pub per_cluster: usize,
    /// Of one team, over all clusters.
    pub per_holder: usize,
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
            per_holder: 32,
            follow: Duration::from_secs(3600),
            idle: Duration::from_secs(1800),
            ticket: Duration::from_secs(30),
            tickets: 1000,
        }
    }
}

type Group = Mutex<HashMap<String, Arc<Semaphore>>>;

/// The places for open streams, over all clusters, for each of them, and for each team.
pub struct Places {
    limits: Limits,
    all: Arc<Semaphore>,
    clusters: Group,
    holders: Group,
}

/// The stream keeps it as long as it is open.
pub struct Place {
    _all: OwnedSemaphorePermit,
    _cluster: OwnedSemaphorePermit,
    _holder: Option<OwnedSemaphorePermit>,
}

fn busy(_: TryAcquireError) -> Error {
    Error::new(Code::Busy, "Too many logs and terminals are open.")
}

fn one_of(group: &Group, name: &str, limit: usize) -> Result<OwnedSemaphorePermit, Error> {
    let mut group = group.lock().unwrap_or_else(|e| e.into_inner());
    // Only those with open streams stay.
    group.retain(|_, places| places.available_permits() < limit);
    let places = group
        .entry(name.to_owned())
        .or_insert_with(|| Arc::new(Semaphore::new(limit)));
    places.clone().try_acquire_owned().map_err(busy)
}

impl Places {
    pub fn new(limits: Limits) -> Self {
        Self {
            limits,
            all: Arc::new(Semaphore::new(limits.streams)),
            clusters: Mutex::default(),
            holders: Mutex::default(),
        }
    }

    /// For the team that the container was opened for, so that one cannot take the places of the others.
    pub fn take(&self, cluster: &str, container: &Container) -> Result<Place, Error> {
        let (limits, holder) = (self.limits, container.holder.as_str());
        Ok(Place {
            _holder: (!holder.is_empty())
                .then(|| one_of(&self.holders, holder, limits.per_holder))
                .transpose()?,
            _cluster: one_of(&self.clusters, cluster, limits.per_cluster)?,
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
    /// The team for which it is opened.
    #[serde(default)]
    pub holder: String,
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

fn check_command(command: &[String]) -> Result<(), Error> {
    if command.is_empty() || command.iter().map(String::len).sum::<usize>() > BUFFER {
        return Err(Error::invalid("The command is empty or too long."));
    }
    Ok(())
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
        check_command(&exec.command)?;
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

/// Starts a command in a container of the pod that the person saw.
async fn attach(
    session: &Session,
    container: &Container,
    command: &[String],
    how: AttachParams,
) -> Result<AttachedProcess, Error> {
    container.verify(session).await?;
    let client = session.cluster().client().clone();
    let api: Api<Pod> = Api::namespaced(client, &container.namespace);
    let how = AttachParams {
        container: Some(container.container.clone()),
        ..how
    };
    let start = api.exec(&container.pod, command.to_vec(), &how);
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

/// Starts the command of a ticket.
pub async fn exec(session: &Session, exec: &Exec) -> Result<AttachedProcess, Error> {
    let how = AttachParams {
        container: None,
        stdin: true,
        stdout: true,
        stderr: false,
        tty: true,
        max_stdin_buf_size: Some(BUFFER),
        max_stdout_buf_size: Some(BUFFER),
        max_stderr_buf_size: None,
    };
    attach(session, &exec.container, &exec.command, how).await
}

/// A command without a terminal: its input in one piece, its output in one answer.
#[derive(Debug, Deserialize)]
pub struct Run {
    #[serde(flatten)]
    pub container: Container,
    pub command: Vec<String>,
    /// Standard base64.
    #[serde(default)]
    pub input: String,
    /// How long the command may take. Such a command also goes on when it writes more than kubelink keeps.
    pub seconds: Option<u64>,
}

#[derive(Debug, Serialize, PartialEq)]
pub struct Ran {
    pub exit_code: i32,
    /// Standard base64 of what the command wrote to its output.
    pub output: String,
    pub error: String,
    /// True when the command wrote more than kubelink keeps. Then it was stopped, unless it has its own time.
    pub truncated: bool,
}

impl Run {
    /// The input as bytes. The text of a refusal never repeats the command or the input.
    fn decoded(&self) -> Result<Vec<u8>, Error> {
        check_command(&self.command)?;
        let too_large = || Error::new(Code::TooLarge, "The input is too large.");
        if self.input.len() > MAX_INPUT.div_ceil(3) * 4 {
            return Err(too_large());
        }
        let bytes = STANDARD
            .decode(&self.input)
            .map_err(|_| Error::invalid("The input is not valid base64."))?;
        if bytes.len() > MAX_INPUT {
            return Err(too_large());
        }
        Ok(bytes)
    }

    fn time(&self) -> Result<Duration, Error> {
        match self.seconds {
            None => Ok(RUN_TIME),
            Some(seconds) if (1..=MAX_RUN_TIME).contains(&seconds) => {
                Ok(Duration::from_secs(seconds))
            }
            Some(_) => Err(Error::invalid(
                "A command can take from 1 second to 10 hours.",
            )),
        }
    }
}

/// What happens when a command writes more than kubelink keeps.
#[derive(Debug, Clone, Copy, PartialEq)]
enum Over {
    Stop,
    /// The rest is read and not kept, so the command goes on to its end.
    Drop,
}

pub async fn run(session: &Session, request: Run) -> Result<Ran, Error> {
    let input = request.decoded()?;
    let end = Instant::now() + request.time()?;
    let over = if request.seconds.is_some() {
        Over::Drop
    } else {
        Over::Stop
    };
    let how = AttachParams {
        container: None,
        stdin: !input.is_empty(),
        stdout: true,
        stderr: true,
        tty: false,
        max_stdin_buf_size: Some(BUFFER),
        max_stdout_buf_size: Some(BUFFER),
        max_stderr_buf_size: Some(BUFFER),
    };
    let mut process = attach(session, &request.container, &request.command, how).await?;
    let ended = within(end, async {
        let (Some(stdout), Some(stderr)) = (process.stdout(), process.stderr()) else {
            return Err(Error::new(Code::Refused, "The command gave no output."));
        };
        let stdin = process.stdin().map(|writer| (writer, input));
        Ok(gather(stdout, stderr, stdin, process.take_status(), over).await)
    })
    .await;
    process.abort();
    ended
}

/// Ends the work at the time, so a command that never ends does not keep its place.
async fn within<T>(end: Instant, work: impl Future<Output = Result<T, Error>>) -> Result<T, Error> {
    timeout_at(end, work).await.unwrap_or_else(|_| {
        Err(Error::new(
            Code::Unreachable,
            "The command did not end in time.",
        ))
    })
}

struct Collected {
    output: Vec<u8>,
    error: Vec<u8>,
    truncated: bool,
    stopped: bool,
}

/// Adds what fits. False when something did not.
fn keep(into: &mut Vec<u8>, data: &[u8], limit: usize) -> bool {
    let room = limit.saturating_sub(into.len());
    into.extend_from_slice(&data[..data.len().min(room)]);
    data.len() <= room
}

/// Reads both outputs together, so that neither one blocks the command. Stops at a limit.
async fn collect(
    mut stdout: impl AsyncRead + Unpin,
    mut stderr: impl AsyncRead + Unpin,
    over: Over,
) -> Collected {
    let mut all = Collected {
        output: Vec::new(),
        error: Vec::new(),
        truncated: false,
        stopped: false,
    };
    let (mut first, mut second) = (vec![0; BUFFER], vec![0; BUFFER]);
    let (mut output_open, mut error_open) = (true, true);
    while output_open || error_open {
        let fits = tokio::select! {
            read = stdout.read(&mut first), if output_open => match read {
                Ok(0) | Err(_) => { output_open = false; true }
                Ok(length) => keep(&mut all.output, &first[..length], MAX_OUTPUT),
            },
            read = stderr.read(&mut second), if error_open => match read {
                Ok(0) | Err(_) => { error_open = false; true }
                Ok(length) => keep(&mut all.error, &second[..length], MAX_ERROR),
            },
        };
        if !fits {
            all.truncated = true;
            if over == Over::Stop {
                all.stopped = true;
                break;
            }
        }
    }
    all
}

/// Writes the input and reads the output at the same time. The input ends when it is all sent.
async fn gather(
    stdout: impl AsyncRead + Unpin,
    stderr: impl AsyncRead + Unpin,
    stdin: Option<(impl AsyncWrite + Unpin, Vec<u8>)>,
    status: Option<impl Future<Output = Option<Status>>>,
    over: Over,
) -> Ran {
    let feed = async move {
        if let Some((mut writer, input)) = stdin {
            // A command can end before it reads all of its input.
            let _ = writer.write_all(&input).await;
            let _ = writer.shutdown().await;
        }
        std::future::pending::<Collected>().await
    };
    let all = tokio::select! {
        all = collect(stdout, stderr, over) => all,
        all = feed => all,
    };
    ran(all, status).await
}

async fn ran(all: Collected, status: Option<impl Future<Output = Option<Status>>>) -> Ran {
    // A command that was stopped has no exit code of its own.
    let exit_code = if all.stopped {
        -1
    } else {
        exit_of(status).await
    };
    Ran {
        exit_code,
        output: STANDARD.encode(&all.output),
        error: String::from_utf8_lossy(&all.error).into_owned(),
        truncated: all.truncated,
    }
}

/// What a command writes, as it comes. Ends with a failure when the command failed, so that a part of a
/// file never looks like all of it. A command that fails before it writes anything is refused.
pub async fn copy_out(
    session: &Session,
    request: Exec,
    place: Place,
    limits: Limits,
) -> Result<impl Stream<Item = Result<Bytes, std::io::Error>> + use<>, Error> {
    check_command(&request.command)?;
    let end = Instant::now() + limits.follow;
    let how = copy_params(false);
    let mut process = attach(session, &request.container, &request.command, how).await?;
    let (Some(stdout), Some(stderr)) = (process.stdout(), process.stderr()) else {
        return Err(no_output());
    };
    let status = process.take_status();
    let open = (Attached(process), place);
    let stream = outgoing(stdout, stderr, status, end).await?;
    Ok(stream.map(move |data| {
        let _open = &open;
        data
    }))
}

/// Each part after its length, and a length of zero at the end. Not every HTTP client notices that a body
/// broke off, so the end is part of the data.
pub fn framed(
    data: impl Stream<Item = Result<Bytes, std::io::Error>>,
) -> impl Stream<Item = Result<Bytes, std::io::Error>> {
    let frame = |part: Bytes| {
        let length = u32::try_from(part.len()).map_err(std::io::Error::other)?;
        Ok(Bytes::from([&length.to_be_bytes()[..], &part].concat()))
    };
    data.map(move |part| part.and_then(frame))
        .chain(futures::stream::iter([Ok(Bytes::from_static(&[0; 4]))]))
}

/// Gives the command a body as its input, as it comes, and its answer at the end.
///
/// A container runtime closes the input of a command that has no output open any more, so `cat > file` alone
/// loses data without an error. The command must keep its output open and tell how much it read.
pub async fn copy_in(
    session: &Session,
    request: Exec,
    body: impl Stream<Item = Result<Bytes, axum::Error>>,
    limits: Limits,
) -> Result<Ran, Error> {
    check_command(&request.command)?;
    let end = Instant::now() + limits.follow;
    let how = copy_params(true);
    let mut process = attach(session, &request.container, &request.command, how).await?;
    let (Some(stdin), Some(stdout), Some(stderr)) =
        (process.stdin(), process.stdout(), process.stderr())
    else {
        return Err(no_output());
    };
    let status = process.take_status();
    // The process ends before its input closes: a command must not take a part as all of it.
    let mut stdin = stdin;
    let open = Attached(process);
    let ended = within(
        end,
        incoming(&mut stdin, body, stdout, stderr, status, MAX_COPY),
    )
    .await;
    drop(open);
    ended
}

fn no_output() -> Error {
    Error::new(Code::Refused, "The command gave no output.")
}

fn copy_params(stdin: bool) -> AttachParams {
    AttachParams {
        container: None,
        stdin,
        stdout: true,
        stderr: true,
        tty: false,
        max_stdin_buf_size: Some(BUFFER),
        max_stdout_buf_size: Some(BUFFER),
        max_stderr_buf_size: Some(BUFFER),
    }
}

/// Stops the connection to the command when nobody reads it any more.
struct Attached(AttachedProcess);

impl Drop for Attached {
    fn drop(&mut self) {
        self.0.abort();
    }
}

struct Outgoing<O, E, S> {
    stdout: O,
    stderr: E,
    status: Option<S>,
    error: Vec<u8>,
    error_open: bool,
}

impl<O, E, S> Outgoing<O, E, S>
where
    O: AsyncRead + Unpin,
    E: AsyncRead + Unpin,
    S: Future<Output = Option<Status>>,
{
    /// The next part, or nothing when the command ended well.
    async fn next(&mut self) -> Result<Option<Bytes>, Error> {
        let (mut first, mut second) = (vec![0; BUFFER], vec![0; BUFFER]);
        loop {
            tokio::select! {
                read = self.stdout.read(&mut first) => match read {
                    Ok(length) if length > 0 => {
                        first.truncate(length);
                        return Ok(Some(first.into()));
                    }
                    _ => break,
                },
                read = self.stderr.read(&mut second), if self.error_open => match read {
                    Ok(length) if length > 0 => {
                        // More text is read and dropped, or it would block the command.
                        keep(&mut self.error, &second[..length], MAX_ERROR);
                    }
                    _ => self.error_open = false,
                },
            }
        }
        let rest = async {
            while self.error_open {
                match self.stderr.read(&mut second).await {
                    Ok(length) if length > 0 => {
                        keep(&mut self.error, &second[..length], MAX_ERROR);
                    }
                    _ => self.error_open = false,
                }
            }
        };
        let _ = timeout(STATUS_TIME, rest).await;
        match exit_of(self.status.take()).await {
            0 => Ok(None),
            code => {
                let text = String::from_utf8_lossy(&self.error);
                let text = match text.trim() {
                    "" => format!("The command ended with code {code}."),
                    text => text.to_owned(),
                };
                Err(Error::new(Code::Refused, text))
            }
        }
    }
}

async fn outgoing(
    stdout: impl AsyncRead + Unpin,
    stderr: impl AsyncRead + Unpin,
    status: Option<impl Future<Output = Option<Status>>>,
    end: Instant,
) -> Result<impl Stream<Item = Result<Bytes, std::io::Error>>, Error> {
    let mut source = Outgoing {
        stdout,
        stderr,
        status,
        error: Vec::new(),
        error_open: true,
    };
    let first = within(end, source.next()).await?;
    let rest = futures::stream::try_unfold(
        (source, first, false),
        move |(mut source, first, begun)| async move {
            let part = match (first, begun) {
                (Some(first), _) => Some(first),
                (None, false) => None,
                (None, true) => within(end, source.next())
                    .await
                    .map_err(|e| std::io::Error::other(e.message))?,
            };
            Ok(part.map(|part| (part, (source, None, true))))
        },
    );
    Ok(rest)
}

/// Writes the body and reads the output at the same time. The input ends only when all of it came.
async fn incoming(
    stdin: &mut (impl AsyncWrite + Unpin),
    body: impl Stream<Item = Result<Bytes, axum::Error>>,
    stdout: impl AsyncRead + Unpin,
    stderr: impl AsyncRead + Unpin,
    status: Option<impl Future<Output = Option<Status>>>,
    limit: u64,
) -> Result<Ran, Error> {
    use std::sync::atomic::Ordering::Relaxed;
    let fed = std::sync::atomic::AtomicBool::new(false);
    let feed = async {
        let mut body = std::pin::pin!(body);
        let mut size = 0;
        while let Some(data) = body.next().await {
            let data =
                data.map_err(|_| Error::new(Code::Invalid, "The input ended before its end."))?;
            size += data.len() as u64;
            if size > limit {
                return Err(Error::new(Code::TooLarge, "The input is too large."));
            }
            if stdin.write_all(&data).await.is_err() {
                break;
            }
        }
        if stdin.shutdown().await.is_ok() {
            fed.store(true, Relaxed);
        }
        // The command can need time after its input ended. Its output tells the end.
        std::future::pending().await
    };
    let all = tokio::select! {
        all = collect(stdout, stderr, Over::Stop) => all,
        failed = feed => return failed,
    };
    let ran = ran(all, status).await;
    if ran.exit_code == 0 && !fed.load(Relaxed) {
        let text = "The command ended before it read all of its input.";
        return Err(Error::new(Code::Refused, text));
    }
    Ok(ran)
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
        let text = exit_text(exit_of(status).await);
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

/// The last message to the terminal server, which reads `exit_code`.
fn exit_text(code: i32) -> String {
    serde_json::json!({"exit_code": code}).to_string()
}

/// The exit code of a command that ended, or -1 when the cluster does not tell.
async fn exit_of(status: Option<impl Future<Output = Option<Status>>>) -> i32 {
    let ended = async {
        match status {
            Some(status) => status.await,
            None => None,
        }
    };
    let status = timeout(STATUS_TIME, ended).await.ok().flatten();
    status.map_or(-1, exit_code)
}

fn exit_code(status: Status) -> i32 {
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
    use tokio::io::DuplexStream;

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
        assert!(path(json!({"tail": 4_000_000})).ends_with("tailLines=50000"));
        assert!(path(json!({})).ends_with("tailLines=50000"));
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
            (0..8000)
                .map(|i| format!("{i} {}\n", "x".repeat(1000)))
                .collect()
        };
        let page = log(&session(long), query(json!({}))).await.unwrap();
        assert!(page.truncated);
        assert!(page.lines.last().unwrap().text.starts_with("7999 "));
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
        let place = places.take("1", &command().container).unwrap();
        let lines = follow(&session, query(json!({})), place, limits)
            .await
            .unwrap();
        assert!(places.take("1", &command().container).is_err());
        let all: Vec<_> = lines.map(Result::unwrap).collect().await;
        assert_eq!(
            all[0],
            "{\"time\":\"2026-12-01T10:00:00.5Z\",\"text\":\"one two\"}\n"
        );
        assert_eq!(all.len(), 2);
        assert!(places.take("1", &command().container).is_ok());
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
        let place = Places::new(limits).take("1", &command().container).unwrap();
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
        let first = [
            places.take("a", &command().container).unwrap(),
            places.take("a", &command().container).unwrap(),
        ];
        assert_eq!(
            places.take("a", &command().container).err().unwrap().code,
            Code::Busy
        );
        let _other = places.take("b", &command().container).unwrap();
        assert_eq!(
            places.take("b", &command().container).err().unwrap().code,
            Code::Busy
        );
        drop(first);
        let _again = [
            places.take("a", &command().container).unwrap(),
            places.take("a", &command().container).unwrap(),
        ];
    }

    #[test]
    fn one_team_cannot_take_every_place() {
        let places = Places::new(Limits {
            per_holder: 1,
            ..Limits::default()
        });
        let of = |holder: &str| Container {
            holder: holder.into(),
            ..command().container
        };
        let first = places.take("a", &of("1")).unwrap();
        assert_eq!(places.take("b", &of("1")).err().unwrap().code, Code::Busy);
        let _other = places.take("a", &of("2")).unwrap();
        drop(first);
        assert!(places.take("b", &of("1")).is_ok());
        let _nobody = [
            places.take("a", &of("")).unwrap(),
            places.take("a", &of("")).unwrap(),
        ];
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
    fn tells_the_terminal_server_the_exit_code_it_reads() {
        let sent: serde_json::Value = serde_json::from_str(&exit_text(130)).unwrap();
        assert_eq!(sent, json!({"exit_code": 130}));
    }

    fn done(value: serde_json::Value) -> Option<std::future::Ready<Option<Status>>> {
        Some(std::future::ready(Some(
            serde_json::from_value(value).unwrap(),
        )))
    }

    fn ok() -> Option<std::future::Ready<Option<Status>>> {
        done(json!({"status": "Success"}))
    }

    /// A command that is no more than a pair of pipes for its output.
    fn pipes() -> (DuplexStream, DuplexStream, DuplexStream, DuplexStream) {
        let (out_read, out_write) = tokio::io::duplex(1024);
        let (err_read, err_write) = tokio::io::duplex(1024);
        (out_read, out_write, err_read, err_write)
    }

    fn no_input() -> Option<(DuplexStream, Vec<u8>)> {
        None
    }

    fn later() -> Instant {
        Instant::now() + Duration::from_secs(10)
    }

    fn failed(code: &str) -> serde_json::Value {
        json!({"status": "Failure", "details": {"causes": [{"reason": "ExitCode", "message": code}]}})
    }

    #[tokio::test]
    async fn gives_the_output_as_it_comes() {
        let (stdout, mut out, stderr, err) = pipes();
        let (go, wait) = tokio::sync::oneshot::channel::<()>();
        tokio::spawn(async move {
            out.write_all(b"one\0\xff").await.unwrap();
            wait.await.unwrap();
            out.write_all(b"two").await.unwrap();
            drop(err);
        });
        let mut data = std::pin::pin!(outgoing(stdout, stderr, ok(), later()).await.unwrap());
        assert_eq!(data.next().await.unwrap().unwrap(), &b"one\0\xff"[..]);
        go.send(()).unwrap();
        assert_eq!(data.next().await.unwrap().unwrap(), &b"two"[..]);
        assert!(data.next().await.is_none());
    }

    #[tokio::test]
    async fn an_output_of_nothing_is_an_empty_file() {
        let (stdout, out, stderr, err) = pipes();
        drop((out, err));
        let data = outgoing(stdout, stderr, ok(), later()).await.unwrap();
        assert_eq!(data.collect::<Vec<_>>().await.len(), 0);
    }

    #[tokio::test]
    async fn a_copy_that_fails_before_its_first_byte_is_refused_with_its_reason() {
        for (said, expected) in [
            ("no such file\n", "no such file"),
            ("", "The command ended with code 4."),
        ] {
            let (stdout, out, stderr, mut err) = pipes();
            tokio::spawn(async move {
                drop(out);
                err.write_all(said.as_bytes()).await.unwrap();
            });
            let answer = outgoing(stdout, stderr, done(failed("4")), later()).await;
            let error = answer.err().unwrap();
            assert_eq!(
                (error.code, error.message.as_str()),
                (Code::Refused, expected)
            );
        }
    }

    #[tokio::test]
    async fn a_copy_that_fails_later_never_looks_complete() {
        let lost: Option<std::future::Ready<Option<Status>>> = Some(std::future::ready(None));
        for status in [done(failed("1")), lost] {
            let (stdout, mut out, stderr, err) = pipes();
            tokio::spawn(async move {
                out.write_all(b"half").await.unwrap();
                drop(err);
            });
            let data = outgoing(stdout, stderr, status, later()).await.unwrap();
            let data: Vec<_> = data.collect().await;
            assert!(data[0].is_ok() && data[1].is_err());
        }
    }

    #[tokio::test]
    async fn an_error_text_without_end_does_not_block_a_copy() {
        let (stdout, mut out, stderr, mut err) = pipes();
        tokio::spawn(async move {
            err.write_all(&vec![b'e'; MAX_ERROR * 3]).await.unwrap();
            out.write_all(b"data").await.unwrap();
        });
        let data = outgoing(stdout, stderr, ok(), later()).await.unwrap();
        let data: Vec<_> = data.collect().await;
        assert!(data.len() == 1 && data[0].as_ref().unwrap() == &b"data"[..]);
    }

    #[tokio::test]
    async fn a_copy_out_ends_with_a_failure_at_the_time() {
        let (stdout, mut out, stderr, _err) = pipes();
        out.write_all(b"half").await.unwrap();
        let end = Instant::now() + Duration::from_millis(50);
        let data = outgoing(stdout, stderr, ok(), end).await.unwrap();
        let data: Vec<_> = data.collect().await;
        assert!(data.len() == 2 && data[1].is_err());
    }

    #[tokio::test]
    async fn marks_each_part_with_its_length_and_the_end() {
        let parts = [Bytes::from_static(b"ab"), Bytes::from(vec![1; 300])];
        let data = framed(futures::stream::iter(parts.map(Ok)));
        let all: Vec<_> = data.map(Result::unwrap).collect().await;
        assert_eq!(all[0], &b"\0\0\0\x02ab"[..]);
        assert_eq!(all[1][..5], [0, 0, 1, 44, 1]);
        assert_eq!(all[2], &[0; 4][..]);
    }

    #[tokio::test]
    async fn a_command_that_ends_well_without_all_of_its_input_is_refused() {
        let (stdout, out, stderr, err) = pipes();
        let (_command_in, mut stdin) = tokio::io::duplex(64);
        drop((out, err));
        let body = futures::stream::iter(vec![Ok(Bytes::from(vec![7; 1000]))]);
        let answer = incoming(&mut stdin, body, stdout, stderr, ok(), 2000).await;
        assert_eq!(answer.unwrap_err().code, Code::Refused);
    }

    type Parts = Vec<Result<Bytes, axum::Error>>;

    /// What the command read, and whether it saw the end of it.
    async fn given(body: Parts, limit: u64) -> (Result<Ran, Error>, Vec<u8>, bool) {
        let (stdout, mut out, stderr, err) = pipes();
        let (mut command_in, mut stdin) = tokio::io::duplex(1024);
        let command = tokio::spawn(async move {
            let (mut all, mut chunk) = (Vec::new(), [0; 700]);
            let read = async {
                loop {
                    match command_in.read(&mut chunk).await.unwrap() {
                        0 => break,
                        length => all.extend_from_slice(&chunk[..length]),
                    }
                }
            };
            let ended = timeout(Duration::from_millis(300), read).await.is_ok();
            let _ = out.write_all(b"stored").await;
            drop((out, err));
            (all, ended)
        });
        let body = futures::stream::iter(body);
        let answer = incoming(&mut stdin, body, stdout, stderr, ok(), limit).await;
        let (all, ended) = command.await.unwrap();
        (answer, all, ended)
    }

    #[tokio::test]
    async fn gives_a_command_the_body_and_its_end() {
        let part = Bytes::from(vec![7; 100_000]);
        let (answer, all, ended) = given(vec![Ok(part.clone()), Ok(part)], 200_000).await;
        let answer = answer.unwrap();
        assert_eq!((answer.exit_code, all.len(), ended), (0, 200_000, true));
        assert_eq!(STANDARD.decode(answer.output).unwrap(), b"stored");
    }

    #[tokio::test]
    async fn a_body_that_breaks_is_never_taken_as_complete() {
        let broken = vec![
            Ok(Bytes::from_static(b"half")),
            Err(axum::Error::new(std::io::Error::other("x"))),
        ];
        let (answer, _, ended) = given(broken, 100).await;
        assert_eq!((answer.unwrap_err().code, ended), (Code::Invalid, false));
    }

    #[tokio::test]
    async fn a_body_over_the_limit_is_never_taken_as_complete() {
        let (answer, _, ended) = given(vec![Ok(Bytes::from_static(b"12345"))], 4).await;
        assert_eq!((answer.unwrap_err().code, ended), (Code::TooLarge, false));
    }

    #[tokio::test]
    async fn gathers_both_outputs_and_the_exit_code() {
        let (stdout, mut out, stderr, mut err) = pipes();
        tokio::spawn(async move {
            out.write_all(b"hello \xff").await.unwrap();
            err.write_all(b"oops").await.unwrap();
        });
        let failed = json!({"status": "Failure", "details": {"causes": [{"reason": "ExitCode", "message": "7"}]}});
        let ran = gather(stdout, stderr, no_input(), done(failed), Over::Stop).await;
        assert_eq!(
            ran,
            Ran {
                exit_code: 7,
                output: STANDARD.encode(b"hello \xff"),
                error: "oops".into(),
                truncated: false,
            }
        );
    }

    #[tokio::test]
    async fn keeps_exactly_the_limit_and_marks_what_was_more() {
        let write = |size: usize| async move {
            let (stdout, mut out, stderr, err) = pipes();
            tokio::spawn(async move {
                let chunk = vec![b'x'; 4096];
                let mut left = size;
                while left > 0 {
                    let part = left.min(chunk.len());
                    if out.write_all(&chunk[..part]).await.is_err() {
                        break;
                    }
                    left -= part;
                }
                // A command that writes too much goes on, and is not waited for.
                if size > MAX_OUTPUT {
                    let _keep = (out, err);
                    std::future::pending::<()>().await;
                }
            });
            let drained = gather(stdout, stderr, no_input(), ok(), Over::Stop);
            tokio::time::timeout(Duration::from_secs(10), drained)
                .await
                .unwrap()
        };
        let full = write(MAX_OUTPUT).await;
        assert!(!full.truncated);
        assert_eq!(STANDARD.decode(&full.output).unwrap().len(), MAX_OUTPUT);
        assert_eq!(full.exit_code, 0);
        let over = write(MAX_OUTPUT + 1).await;
        assert!(over.truncated);
        assert_eq!(STANDARD.decode(&over.output).unwrap().len(), MAX_OUTPUT);
        assert_eq!(over.exit_code, -1);
    }

    #[tokio::test]
    async fn a_command_with_its_own_time_goes_on_after_the_limit() {
        let (stdout, mut out, stderr, err) = pipes();
        tokio::spawn(async move {
            out.write_all(&vec![b'x'; MAX_OUTPUT + 100_000])
                .await
                .unwrap();
            drop(err);
        });
        let all = gather(stdout, stderr, no_input(), ok(), Over::Drop);
        let ran = tokio::time::timeout(Duration::from_secs(10), all)
            .await
            .unwrap();
        assert_eq!(STANDARD.decode(&ran.output).unwrap().len(), MAX_OUTPUT);
        assert_eq!((ran.truncated, ran.exit_code), (true, 0));
    }

    #[test]
    fn a_command_asks_for_at_most_ten_hours() {
        let time = |change| run_of(change).time();
        assert_eq!(time(json!({})).unwrap(), RUN_TIME);
        assert_eq!(time(json!({"seconds": 36_000})).unwrap().as_secs(), 36_000);
        for bad in [0, 36_001, u64::MAX] {
            assert_eq!(
                time(json!({"seconds": bad})).unwrap_err().code,
                Code::Invalid
            );
        }
    }

    #[tokio::test]
    async fn stops_at_the_limit_of_the_error_text() {
        let (stdout, out, stderr, mut err) = pipes();
        tokio::spawn(async move {
            let _keep = out;
            let _ = err.write_all(&vec![b'e'; MAX_ERROR + 1]).await;
            std::future::pending::<()>().await;
        });
        let ran = tokio::time::timeout(
            Duration::from_secs(10),
            gather(stdout, stderr, no_input(), ok(), Over::Stop),
        )
        .await
        .unwrap();
        assert!(ran.truncated);
        assert_eq!((ran.error.len(), ran.exit_code), (MAX_ERROR, -1));
    }

    #[tokio::test]
    async fn sends_a_large_input_while_the_command_answers_with_it() {
        let input: Vec<u8> = (0..MAX_INPUT).map(|i| (i % 251) as u8).collect();
        let (stdout, mut out, stderr, err) = pipes();
        let (mut command_in, stdin) = tokio::io::duplex(1024);
        // Like `cat`: it writes while it reads, so neither side may wait for the other.
        tokio::spawn(async move {
            let mut chunk = [0; 700];
            loop {
                let length = command_in.read(&mut chunk).await.unwrap();
                if length == 0 {
                    break;
                }
                out.write_all(&chunk[..length]).await.unwrap();
            }
            drop(err);
        });
        let all = gather(
            stdout,
            stderr,
            Some((stdin, input.clone())),
            ok(),
            Over::Stop,
        );
        let ran = tokio::time::timeout(Duration::from_secs(10), all)
            .await
            .unwrap();
        assert!(!ran.truncated);
        assert_eq!(STANDARD.decode(&ran.output).unwrap(), input);
    }

    #[tokio::test]
    async fn a_command_that_ends_without_its_input_is_not_waited_for() {
        let (stdout, mut out, stderr, err) = pipes();
        let (command_in, stdin) = tokio::io::duplex(16);
        tokio::spawn(async move {
            drop(command_in);
            out.write_all(b"done").await.unwrap();
            drop(err);
        });
        let input = vec![1; 1000];
        let all = gather(stdout, stderr, Some((stdin, input)), ok(), Over::Stop);
        let ran = tokio::time::timeout(Duration::from_secs(10), all)
            .await
            .unwrap();
        assert_eq!(STANDARD.decode(&ran.output).unwrap(), b"done");
    }

    #[tokio::test]
    async fn a_command_that_never_ends_is_a_failure_at_the_time() {
        let (stdout, out, stderr, err) = pipes();
        let end = Instant::now() + Duration::from_millis(30);
        let error = within(end, async {
            Ok(gather(stdout, stderr, no_input(), ok(), Over::Stop).await)
        })
        .await
        .unwrap_err();
        assert_eq!(error.code, Code::Unreachable);
        assert_eq!(error.message, "The command did not end in time.");
        drop((out, err));
    }

    fn run_of(change: serde_json::Value) -> Run {
        let mut value = json!({"namespace": "n", "pod": "p", "uid": "u1", "container": "c", "command": ["cat"]});
        for (key, new) in change.as_object().unwrap() {
            value[key] = new.clone();
        }
        serde_json::from_value(value).unwrap()
    }

    #[test]
    fn takes_input_in_base64_within_its_limit() {
        let decoded = |change| run_of(change).decoded();
        assert_eq!(decoded(json!({})).unwrap(), b"");
        assert_eq!(decoded(json!({"input": "aGk="})).unwrap(), b"hi");
        let most = STANDARD.encode(vec![0; MAX_INPUT]);
        assert_eq!(decoded(json!({"input": most})).unwrap().len(), MAX_INPUT);
        let more = STANDARD.encode(vec![0; MAX_INPUT + 1]);
        assert_eq!(
            decoded(json!({"input": more})).unwrap_err().code,
            Code::TooLarge
        );
        let huge = "A".repeat(MAX_INPUT * 2);
        assert_eq!(
            decoded(json!({"input": huge})).unwrap_err().code,
            Code::TooLarge
        );
        for bad in ["not base64!", "aGk", "aGk=="] {
            let error = decoded(json!({"input": bad})).unwrap_err();
            assert_eq!(error.code, Code::Invalid, "{bad}");
            assert!(!error.message.contains(bad));
        }
    }

    #[test]
    fn a_run_needs_a_short_command_that_it_never_repeats() {
        for command_line in [json!([]), json!(["x".repeat(BUFFER + 1)])] {
            let error = run_of(json!({"command": command_line})).decoded();
            assert_eq!(error.unwrap_err().code, Code::Invalid);
        }
        let secret = run_of(json!({"command": ["secret-command"], "input": "!secret-input"}));
        let message = secret.decoded().unwrap_err().message;
        assert!(!message.contains("secret"), "{message}");
    }

    #[tokio::test]
    async fn a_run_in_a_pod_that_took_the_name_is_refused() {
        let session = session(|_| TWO.into());
        let error = run(&session, run_of(json!({"uid": "u0"})))
            .await
            .unwrap_err();
        assert_eq!(error.code, Code::Conflict);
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
