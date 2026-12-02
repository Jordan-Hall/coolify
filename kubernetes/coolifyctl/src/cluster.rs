//! Commands for the cluster of this server and the Helm release of Coolify.
use crate::{
    release,
    system::{Cmd, Output, System, last_lines},
};
use anyhow::{Context, Result, bail, ensure};
use serde_json::Value;
use std::time::Duration;

pub const NAMESPACE: &str = "coolify-system";
pub const RELEASE: &str = "coolify";
pub const K3S: &str = "/usr/local/bin/k3s";
pub const HELM: &str = "/usr/local/lib/coolify/helm";
pub const KUBECONFIG: &str = "/etc/rancher/k3s/k3s.yaml";
/// An upgrade without a result for this long was killed.
const PENDING_EXPIRES: u64 = 15 * 60;

pub struct Cluster<'a> {
    pub system: &'a dyn System,
}

impl Cluster<'_> {
    fn kubectl_cmd(args: &[&str]) -> Cmd {
        Cmd::new([K3S, "kubectl"].into_iter().chain(args.iter().copied())).env("KUBECONFIG", KUBECONFIG)
    }

    pub fn kubectl(&self, args: &[&str]) -> Result<String> {
        self.system.run(&Self::kubectl_cmd(args))
    }

    pub fn try_kubectl(&self, args: &[&str]) -> Result<Output> {
        self.system.output(&Self::kubectl_cmd(args))
    }

    /// The object goes through the input, so a Secret is not in the process list.
    pub fn apply(&self, object: &Value) -> Result<()> {
        self.system
            .run(&Self::kubectl_cmd(&["apply", "--server-side", "--force-conflicts", "--field-manager=coolifyctl", "-f", "-"]).input(object.to_string()))?;
        Ok(())
    }

    pub fn create(&self, object: &Value) -> Result<()> {
        self.system.run(&Self::kubectl_cmd(&["create", "-f", "-"]).input(object.to_string()))?;
        Ok(())
    }

    pub fn send_file(&self, args: &[&str], file: &str) -> Result<String> {
        self.system.run(&Self::kubectl_cmd(args).input_file(file))
    }

    /// The object, or nothing when it does not exist.
    pub fn get(&self, kind: &str, name: &str) -> Result<Option<Value>> {
        let text = self.kubectl(&["-n", NAMESPACE, "get", kind, name, "--ignore-not-found", "-o", "json"])?;
        if text.trim().is_empty() {
            return Ok(None);
        }
        Ok(Some(serde_json::from_str(&text).with_context(|| format!("cannot read {kind} {name}"))?))
    }

    pub fn list(&self, kind: &str, selector: &str) -> Result<Vec<Value>> {
        let text = self.kubectl(&["-n", NAMESPACE, "get", kind, "-l", selector, "-o", "json"])?;
        let mut list: Value = serde_json::from_str(&text).with_context(|| format!("cannot read the {kind}"))?;
        Ok(list["items"].as_array_mut().map(std::mem::take).unwrap_or_default())
    }

    fn helm_cmd(args: &[&str]) -> Cmd {
        // Helm keeps no state on this server. HOME can be absent in a service.
        Cmd::new([HELM].into_iter().chain(args.iter().copied()).chain(["--namespace", NAMESPACE]))
            .env("KUBECONFIG", KUBECONFIG)
            .env("HOME", "/root")
    }

    pub fn helm(&self, args: &[&str]) -> Result<String> {
        self.system.run(&Self::helm_cmd(args))
    }

    /// The revisions of the release, oldest first. Nothing when it was never installed.
    pub fn history(&self) -> Result<Vec<Value>> {
        let output = self.system.output(&Self::helm_cmd(&["history", RELEASE, "--output", "json"]))?;
        if !output.ok {
            if output.stderr.contains("not found") {
                return Ok(Vec::new());
            }
            bail!("The Helm release cannot be read: {}", last_lines(&output.stderr));
        }
        serde_json::from_str(&output.stdout).context("The Helm release cannot be read")
    }

    /// Stops when somebody else owns the release or works on it. Frees a release that a killed command left locked.
    pub fn prepare_release(&self) -> Result<()> {
        let history = self.history()?;
        let Some(last) = history.last() else { return Ok(()) };
        let values: Value = serde_json::from_str(&self.helm(&["get", "values", RELEASE, "--output", "json"])?).context("The values of the release cannot be read")?;
        ensure!(
            values["owner"] == "coolifyctl",
            "Helm, Argo CD or Flux manages this Coolify, so this program does not change it. Upgrade it with:\n  helm upgrade {RELEASE} {} --namespace {NAMESPACE} --version {} --reset-then-reuse-values",
            release::CHART_ADDRESS,
            release::VERSION
        );
        for job in self.list("jobs", "app.kubernetes.io/part-of=coolify,app.kubernetes.io/component=upgrade")? {
            ensure!(
                job["status"]["active"].as_u64().unwrap_or(0) == 0,
                "The dashboard upgrades Coolify now. Try again when it is finished"
            );
        }
        if last["status"].as_str().is_some_and(|status| status.starts_with("pending")) {
            let revision = last["revision"].as_u64().context("The Helm release has no revision")?;
            let name = format!("sh.helm.release.v1.{RELEASE}.v{revision}");
            let secret = self.get("secret", &name)?.context("The Helm release cannot be read")?;
            let age = self
                .system
                .now()
                .saturating_sub(seconds(secret["metadata"]["creationTimestamp"].as_str().unwrap_or_default())?);
            ensure!(
                age > PENDING_EXPIRES,
                "Another Helm command is changing Coolify. Try again in {} minutes",
                (PENDING_EXPIRES - age) / 60 + 1
            );
            self.kubectl(&["-n", NAMESPACE, "delete", "secret", &name])?;
        }
        Ok(())
    }

    /// The dashboard can upgrade Coolify too, so the cluster knows the version better than the saved state.
    pub fn refuse_downgrade(&self) -> Result<()> {
        let history = self.history()?;
        if history.is_empty() {
            return Ok(());
        }
        let values: Value = serde_json::from_str(&self.helm(&["get", "values", RELEASE, "--output", "json"])?).context("The values of the release cannot be read")?;
        // A revision that failed or was stopped after the running one can have changed the database already.
        let running = history.iter().rposition(|revision| revision["status"] == "deployed").unwrap_or(0);
        let versions = history[running..].iter().map(|revision| &revision["app_version"]);
        for version in versions.chain([&values["image"]["tag"]]).filter_map(Value::as_str) {
            ensure!(
                release::compare(version, release::VERSION).is_le(),
                "Coolify {version} is installed and cannot go back to {}. Restore a backup of that version instead",
                release::VERSION
            );
        }
        Ok(())
    }

    /// The objects of the installed release.
    pub fn manifest(&self) -> Result<Vec<Value>> {
        let text = self.helm(&["get", "manifest", RELEASE])?;
        let json = self.system.run(&Self::kubectl_cmd(&["create", "--dry-run=client", "-o", "json", "-f", "-"]).input(text))?;
        let mut objects = Vec::new();
        for value in serde_json::Deserializer::from_str(&json).into_iter::<Value>() {
            let mut value = value.context("The release cannot be read")?;
            match value["items"].as_array_mut() {
                Some(items) => objects.append(items),
                None => objects.push(value),
            }
        }
        Ok(objects)
    }

    /// Calls the check until it returns nothing. The last reason is the error.
    pub fn wait(&self, what: &str, time: Duration, mut check: impl FnMut() -> Result<Option<String>>) -> Result<()> {
        let end = self.system.now() + time.as_secs();
        loop {
            let reason = match check() {
                Ok(None) => return Ok(()),
                Ok(Some(reason)) => reason,
                Err(error) => format!("{error:#}"),
            };
            if self.system.now() >= end {
                bail!("{what} did not finish in {} minutes: {reason}", time.as_secs() / 60);
            }
            self.system.sleep(Duration::from_secs(3));
        }
    }

    /// Waits for a Job. Its log is the reason of a failure.
    pub fn wait_job(&self, name: &str, time: Duration) -> Result<()> {
        let mut failed = None;
        self.wait(&format!("The Job {name}"), time, || {
            let job = self.get("job", name)?.with_context(|| format!("The Job {name} does not exist"))?;
            let done = |kind: &str| {
                job["status"]["conditions"]
                    .as_array()
                    .is_some_and(|all| all.iter().any(|one| one["type"] == kind && one["status"] == "True"))
            };
            if done("Failed") {
                failed = Some(job["status"]["conditions"].to_string());
                return Ok(None);
            }
            Ok((!done("Complete")).then(|| job["status"].to_string()))
        })?;
        if let Some(reason) = failed {
            let log = self.try_kubectl(&["-n", NAMESPACE, "logs", &format!("job/{name}"), "--tail=20"])?;
            bail!("{}", if log.stdout.trim().is_empty() { reason } else { last_lines(&log.stdout) });
        }
        Ok(())
    }
}

/// Seconds since 1970 of a Kubernetes time such as 2026-01-02T03:04:05Z.
fn seconds(time: &str) -> Result<u64> {
    let number = |range| {
        time.get(range)
            .and_then(|text: &str| text.parse::<u64>().ok())
            .with_context(|| format!("\"{time}\" is not a time"))
    };
    let (year, month, day) = (number(0..4)?, number(5..7)?, number(8..10)?);
    let (y, m) = if month > 2 { (year, month - 3) } else { (year - 1, month + 9) };
    let days = 365 * y + y / 4 - y / 100 + y / 400 + (153 * m + 2) / 5 + day - 1;
    Ok((days - 719_468) * 86_400 + number(11..13)? * 3600 + number(14..16)? * 60 + number(17..19)?)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::system::fake::Fake;

    fn release(server: &Fake, owner: &str, status: &str) {
        server.prints("helm history", &format!(r#"[{{"revision":1,"status":"deployed"}},{{"revision":2,"status":"{status}"}}]"#));
        server.prints("get values", &format!(r#"{{"owner":"{owner}"}}"#));
        server.prints("get jobs", r#"{"items":[]}"#);
    }

    #[test]
    fn kubernetes_times_are_read() {
        assert_eq!(seconds("1970-01-01T00:00:00Z").unwrap(), 0);
        assert_eq!(seconds("2024-02-29T12:30:05Z").unwrap(), 1_709_209_805);
        assert!(seconds("").is_err());
    }

    #[test]
    fn an_object_goes_through_the_input() {
        let server = Fake::new();
        Cluster { system: &server }
            .apply(&serde_json::json!({"kind": "Secret", "stringData": {"key": "hidden"}}))
            .unwrap();
        let cmd = server.find("apply");
        assert!(!cmd.line().contains("hidden") && matches!(&cmd.input, crate::system::Input::Text(text) if text.contains("hidden")));
    }

    #[test]
    fn a_release_of_helm_is_never_taken_over() {
        for owner in ["helm", ""] {
            let server = Fake::new();
            release(&server, owner, "deployed");
            let error = Cluster { system: &server }.prepare_release().unwrap_err().to_string();
            assert!(error.contains("helm upgrade coolify oci://"), "{error}");
            assert!(!server.ran("delete"));
        }
    }

    #[test]
    fn a_first_installation_needs_no_preparation() {
        let server = Fake::new();
        server.fails("helm history", "Error: release: not found");
        Cluster { system: &server }.prepare_release().unwrap();
        server.fails("helm history", "Error: connection refused");
        assert!(Cluster { system: &server }.prepare_release().is_err());
    }

    #[test]
    fn an_upgrade_from_the_dashboard_is_not_disturbed() {
        let server = Fake::new();
        release(&server, "coolifyctl", "pending-upgrade");
        server.prints("get jobs", r#"{"items":[{"status":{"active":1}}]}"#);
        assert!(Cluster { system: &server }.prepare_release().unwrap_err().to_string().contains("dashboard"));
        assert!(!server.ran("delete"));
    }

    #[test]
    fn only_an_old_lock_is_freed() {
        for (created, freed) in [("1970-01-12T13:40:00Z", false), ("1970-01-12T13:00:00Z", true)] {
            // The clock of the fake server starts at 1970-01-12T13:46:40Z.
            let server = Fake::new();
            release(&server, "coolifyctl", "pending-upgrade");
            server.prints("get secret", &format!(r#"{{"metadata":{{"creationTimestamp":"{created}"}}}}"#));
            assert_eq!(Cluster { system: &server }.prepare_release().is_ok(), freed, "{created}");
            assert_eq!(server.ran("delete secret sh.helm.release.v1.coolify.v2"), freed, "{created}");
        }
    }

    #[test]
    fn the_manifest_can_be_a_list_or_single_objects() {
        for json in [r#"{"kind":"A"} {"kind":"B"}"#, r#"{"kind":"List","items":[{"kind":"A"},{"kind":"B"}]}"#] {
            let server = Fake::new();
            server.prints("--dry-run=client", json);
            let kinds: Vec<_> = Cluster { system: &server }.manifest().unwrap().iter().map(|object| object["kind"].clone()).collect();
            assert_eq!(kinds, ["A", "B"]);
        }
    }

    #[test]
    fn a_failed_job_tells_its_log() {
        let server = Fake::new();
        server.prints("get job ", r#"{"status":{"conditions":[{"type":"Failed","status":"True","message":"limit"}]}}"#);
        server.prints("logs job/x", "line\nThe backup file cannot be read.\n");
        let error = Cluster { system: &server }.wait_job("x", Duration::from_secs(60)).unwrap_err().to_string();
        assert!(error.contains("cannot be read"), "{error}");
        server.prints("get job ", r#"{"status":{"conditions":[{"type":"Complete","status":"True"}]}}"#);
        Cluster { system: &server }.wait_job("x", Duration::from_secs(60)).unwrap();
        server.prints("get job ", r#"{"status":{"active":1}}"#);
        assert!(
            Cluster { system: &server }
                .wait_job("x", Duration::from_secs(60))
                .unwrap_err()
                .to_string()
                .contains("did not finish")
        );
    }
}
