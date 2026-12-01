//! The server: commands, files and time. Tests replace it.
use anyhow::{Context, Result, bail};
use std::{
    fs,
    io::{Read, Write},
    os::unix::fs::{OpenOptionsExt, PermissionsExt},
    path::{Path, PathBuf},
    process::{Command, Stdio},
    time::Duration,
};

/// A program with its arguments. Secrets go in the input, never in the arguments, because other users see arguments.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Cmd {
    pub args: Vec<String>,
    pub env: Vec<(String, String)>,
    pub input: Input,
}

#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub enum Input {
    #[default]
    None,
    Text(String),
    File(PathBuf),
}

impl Cmd {
    pub fn new<S: Into<String>>(args: impl IntoIterator<Item = S>) -> Self {
        Self {
            args: args.into_iter().map(Into::into).collect(),
            ..Self::default()
        }
    }

    pub fn env(mut self, name: &str, value: impl Into<String>) -> Self {
        self.env.push((name.to_owned(), value.into()));
        self
    }

    pub fn input(mut self, text: impl Into<String>) -> Self {
        self.input = Input::Text(text.into());
        self
    }

    pub fn input_file(mut self, path: impl Into<PathBuf>) -> Self {
        self.input = Input::File(path.into());
        self
    }

    pub fn line(&self) -> String {
        self.args.join(" ")
    }
}

#[derive(Debug, Clone, Default)]
pub struct Output {
    pub ok: bool,
    pub stdout: String,
    pub stderr: String,
}

pub trait System {
    fn output(&self, cmd: &Cmd) -> Result<Output>;
    /// Where the files of the server are. Only tests use another directory than "/".
    fn root(&self) -> &Path;
    fn sleep(&self, time: Duration);
    /// Seconds since a fixed moment.
    fn now(&self) -> u64;
    fn log(&self, text: &str);
    fn var(&self, name: &str) -> Option<String>;

    fn run(&self, cmd: &Cmd) -> Result<String> {
        let output = self.output(cmd)?;
        if !output.ok {
            bail!("{} failed: {}", cmd.line(), last_lines(&output.stderr));
        }
        Ok(output.stdout)
    }

    fn succeeds(&self, cmd: &Cmd) -> bool {
        self.output(cmd).is_ok_and(|output| output.ok)
    }

    fn path(&self, path: &str) -> PathBuf {
        self.root().join(path.trim_start_matches('/'))
    }

    fn exists(&self, path: &str) -> bool {
        self.path(path).exists()
    }

    fn read(&self, path: &str) -> Option<String> {
        fs::read_to_string(self.path(path)).ok()
    }

    /// Replaces the file in one step, so an interruption leaves the old or the new file.
    fn write(&self, path: &str, text: &str, mode: u32) -> Result<()> {
        write_atomic(&self.path(path), text.as_bytes(), mode)
    }

    fn remove(&self, path: &str) -> Result<()> {
        match fs::remove_file(self.path(path)) {
            Err(error) if error.kind() != std::io::ErrorKind::NotFound => Err(error).with_context(|| format!("cannot remove {path}")),
            _ => Ok(()),
        }
    }
}

pub fn write_atomic(path: &Path, bytes: &[u8], mode: u32) -> Result<()> {
    let context = || format!("cannot write {}", path.display());
    // A device or a directory is never replaced.
    if let Ok(metadata) = fs::symlink_metadata(path) {
        anyhow::ensure!(metadata.is_file() || metadata.is_symlink(), "{} is not a file", path.display());
    }
    let directory = path.parent().with_context(context)?;
    fs::create_dir_all(directory).with_context(context)?;
    let part = directory.join(format!(".{}.part", path.file_name().with_context(context)?.to_string_lossy()));
    let _ = fs::remove_file(&part);
    let mut file = fs::OpenOptions::new().write(true).create_new(true).mode(mode).open(&part).with_context(context)?;
    file.write_all(bytes).with_context(context)?;
    file.set_permissions(fs::Permissions::from_mode(mode)).with_context(context)?;
    file.sync_all().with_context(context)?;
    fs::rename(&part, path).with_context(context)
}

pub fn last_lines(text: &str) -> String {
    let lines: Vec<_> = text.trim().lines().collect();
    lines[lines.len().saturating_sub(5)..].join(" / ")
}

#[derive(Default)]
pub struct Server {
    log: Option<PathBuf>,
}

impl Server {
    pub fn new(log: PathBuf) -> Result<Self> {
        write_atomic(&log, b"", 0o600)?;
        Ok(Self { log: Some(log) })
    }
}

impl System for Server {
    fn output(&self, cmd: &Cmd) -> Result<Output> {
        self.log(&format!("$ {}", cmd.line()));
        let (program, args) = cmd.args.split_first().context("empty command")?;
        let stdin = match &cmd.input {
            Input::None => Stdio::null(),
            Input::Text(_) => Stdio::piped(),
            Input::File(path) => fs::File::open(path).with_context(|| format!("cannot read {}", path.display()))?.into(),
        };
        let mut child = Command::new(program)
            .args(args)
            .envs(cmd.env.iter().map(|(name, value)| (name, value)))
            .stdin(stdin)
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .with_context(|| format!("cannot start {program}"))?;
        let input = child.stdin.take();
        let mut stderr = child.stderr.take().context("no stderr")?;
        let (out, err) = std::thread::scope(|scope| {
            let err = scope.spawn(move || {
                let mut bytes = Vec::new();
                let _ = stderr.read_to_end(&mut bytes);
                bytes
            });
            if let (Some(mut input), Input::Text(text)) = (input, &cmd.input) {
                // A program may end before it reads everything. Its exit code tells the result.
                scope.spawn(move || input.write_all(text.as_bytes()).ok());
            }
            let mut bytes = Vec::new();
            if let Some(mut out) = child.stdout.take() {
                let _ = out.read_to_end(&mut bytes);
            }
            (bytes, err.join().unwrap_or_default())
        });
        let status = child.wait().with_context(|| format!("cannot wait for {program}"))?;
        let output = Output {
            ok: status.success(),
            stdout: String::from_utf8_lossy(&out).into_owned(),
            stderr: String::from_utf8_lossy(&err).into_owned(),
        };
        // The normal output can contain a Secret, so only errors go to the log.
        if !output.stderr.trim().is_empty() {
            self.log(output.stderr.trim());
        }
        Ok(output)
    }

    fn root(&self) -> &Path {
        Path::new("/")
    }

    fn sleep(&self, time: Duration) {
        std::thread::sleep(time);
    }

    fn now(&self) -> u64 {
        std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map_or(0, |time| time.as_secs())
    }

    fn log(&self, text: &str) {
        if let Some(log) = &self.log
            && let Ok(mut file) = fs::OpenOptions::new().append(true).open(log)
        {
            let _ = writeln!(file, "{text}");
        }
    }

    fn var(&self, name: &str) -> Option<String> {
        std::env::var(name).ok().filter(|value| !value.is_empty())
    }
}

#[cfg(test)]
pub mod fake {
    use super::*;
    use std::cell::{Cell, RefCell};
    use std::collections::HashMap;

    type Answer = Box<dyn Fn(&Cmd) -> Option<Output>>;

    /// A server in a temporary directory. The newest matching answer wins; commands without one succeed.
    pub struct Fake {
        pub directory: tempfile::TempDir,
        pub ran: RefCell<Vec<Cmd>>,
        pub vars: HashMap<String, String>,
        answers: RefCell<Vec<Answer>>,
        clock: Cell<u64>,
    }

    impl Fake {
        pub fn new() -> Self {
            Self {
                directory: tempfile::tempdir().unwrap(),
                ran: RefCell::default(),
                vars: HashMap::new(),
                answers: RefCell::default(),
                clock: Cell::new(1_000_000),
            }
        }

        pub fn answer(&self, answer: impl Fn(&Cmd) -> Option<Output> + 'static) {
            self.answers.borrow_mut().push(Box::new(answer));
        }

        /// Every command that contains the text prints this.
        pub fn prints(&self, part: &str, stdout: &str) {
            let (part, stdout) = (part.to_owned(), stdout.to_owned());
            self.answer(move |cmd| {
                cmd.line().contains(&part).then(|| Output {
                    ok: true,
                    stdout: stdout.clone(),
                    stderr: String::new(),
                })
            });
        }

        pub fn fails(&self, part: &str, stderr: &str) {
            let (part, stderr) = (part.to_owned(), stderr.to_owned());
            self.answer(move |cmd| {
                cmd.line().contains(&part).then(|| Output {
                    ok: false,
                    stdout: String::new(),
                    stderr: stderr.clone(),
                })
            });
        }

        pub fn lines(&self) -> Vec<String> {
            self.ran.borrow().iter().map(Cmd::line).collect()
        }

        pub fn ran(&self, part: &str) -> bool {
            self.lines().iter().any(|line| line.contains(part))
        }

        pub fn find(&self, part: &str) -> Cmd {
            self.ran
                .borrow()
                .iter()
                .rev()
                .find(|cmd| cmd.line().contains(part))
                .cloned()
                .unwrap_or_else(|| panic!("{part} in {:#?}", self.lines()))
        }
    }

    impl System for Fake {
        fn output(&self, cmd: &Cmd) -> Result<Output> {
            self.ran.borrow_mut().push(cmd.clone());
            self.clock.set(self.clock.get() + 1);
            let found = self.answers.borrow().iter().rev().find_map(|answer| answer(cmd));
            Ok(found.unwrap_or(Output { ok: true, ..Output::default() }))
        }

        fn root(&self) -> &Path {
            self.directory.path()
        }

        fn sleep(&self, time: Duration) {
            self.clock.set(self.clock.get() + time.as_secs().max(1));
        }

        fn now(&self) -> u64 {
            self.clock.get()
        }

        fn log(&self, _: &str) {}

        fn var(&self, name: &str) -> Option<String> {
            self.vars.get(name).cloned()
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn server(directory: &Path) -> Server {
        Server::new(directory.join("log")).unwrap()
    }

    #[test]
    fn a_command_gets_its_input_and_returns_both_outputs() {
        let directory = tempfile::tempdir().unwrap();
        let server = server(directory.path());
        let big = "x".repeat(300_000);
        let output = server
            .output(&Cmd::new(["sh", "-c", "cat; head -c 300000 /dev/zero | tr '\\0' e >&2; exit 3"]).input(&big))
            .unwrap();
        assert_eq!((output.ok, output.stdout.len(), output.stderr.len()), (false, 300_000, 300_000));
        assert!(server.output(&Cmd::new(["true"]).input(big)).unwrap().ok);
    }

    #[test]
    fn the_log_has_commands_and_errors_but_no_input_and_no_output() {
        let directory = tempfile::tempdir().unwrap();
        let server = server(directory.path());
        server
            .run(&Cmd::new(["sh", "-c", "cat; echo broken >&2"]).env("TOKEN", "secret1").input("secret2"))
            .unwrap();
        let log = fs::read_to_string(directory.path().join("log")).unwrap();
        assert!(log.contains("$ sh -c cat") && log.contains("broken") && !log.contains("secret"), "{log}");
        assert_eq!(fs::metadata(directory.path().join("log")).unwrap().permissions().mode() & 0o777, 0o600);
    }

    #[test]
    fn a_file_is_replaced_with_its_own_mode() {
        let directory = tempfile::tempdir().unwrap();
        let path = directory.path().join("a/b");
        write_atomic(&path, b"one", 0o644).unwrap();
        write_atomic(&path, b"two", 0o600).unwrap();
        assert_eq!(fs::read(&path).unwrap(), b"two");
        assert_eq!(fs::metadata(&path).unwrap().permissions().mode() & 0o777, 0o600);
        assert_eq!(fs::read_dir(path.parent().unwrap()).unwrap().count(), 1);
    }

    #[test]
    fn a_failed_command_tells_why() {
        let directory = tempfile::tempdir().unwrap();
        let error = server(directory.path()).run(&Cmd::new(["sh", "-c", "echo no space >&2; exit 1"])).unwrap_err();
        assert!(error.to_string().contains("no space"));
    }

    #[test]
    fn a_device_is_never_replaced() {
        assert!(write_atomic(Path::new("/dev/null"), b"", 0o600).unwrap_err().to_string().contains("not a file"));
        assert!(write_atomic(tempfile::tempdir().unwrap().path(), b"", 0o600).is_err());
    }

    #[test]
    fn a_server_without_a_log_writes_nothing() {
        let server = Server::default();
        assert_eq!(server.run(&Cmd::new(["echo", "x"])).unwrap(), "x\n");
        server.log("nothing");
    }
}
