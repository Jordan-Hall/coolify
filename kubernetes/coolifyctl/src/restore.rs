//! Replaces the database of Coolify with a backup file.
use crate::{
    cluster::{Cluster, NAMESPACE},
    install::healthy,
    options::STATE,
    system::{Cmd, System, last_lines},
    ui::Ui,
};
use anyhow::{Context, Result, ensure};
use serde_json::{Value, json};
use std::{path::Path, time::Duration};

pub const STEPS: usize = 5;
const BACKUPS: &str = "/var/www/html/storage/app/backups";
const UPLOADS: &str = "coolify/restore";

/// The copy of the migration Job with another name and command.
fn job(migration: &Value, name: &str, command: &[&str], once: bool) -> Value {
    let mut spec = migration["spec"].clone();
    if once {
        // A restore changes everything, so it never starts again by itself.
        spec["backoffLimit"] = 0.into();
        spec["template"]["spec"]["restartPolicy"] = "Never".into();
    }
    spec["ttlSecondsAfterFinished"] = 604_800.into();
    spec["template"]["spec"]["containers"][0]["command"] = json!(command);
    json!({"apiVersion": "batch/v1", "kind": "Job", "metadata": {"name": name, "namespace": NAMESPACE, "labels": migration["metadata"]["labels"]}, "spec": spec})
}

pub fn run(system: &dyn System, file: &str, ui: &mut Ui) -> Result<()> {
    let cluster = Cluster { system };
    ensure!(system.exists(STATE), "Coolify is not installed on K3s on this server");

    ui.start("Checking the backup");
    ensure!(system.path(file).is_file(), "{file} is not a file");
    let sum = system.run(&Cmd::new(["sha256sum", "--", &system.path(file).display().to_string()]))?;
    let sum = sum.split_whitespace().next().context("The checksum of the backup cannot be read")?.to_owned();
    cluster.prepare_release().context("Nothing was changed")?;
    let manifest = cluster.manifest()?;
    let migration = manifest.iter().find(|object| object["kind"] == "Job").context("The release has no migration Job")?;
    let deployments: Vec<(String, u64)> = manifest
        .iter()
        .filter(|object| object["kind"] == "Deployment")
        .filter_map(|object| Some((object["metadata"]["name"].as_str()?.to_owned(), object["spec"]["replicas"].as_u64().unwrap_or(1))))
        .collect();
    ensure!(!deployments.is_empty(), "The release has no Deployments");
    ui.done();

    ui.start("Copying the backup into the cluster");
    let id = system.now();
    let name = Path::new(file).file_name().map(|name| name.to_string_lossy().into_owned()).unwrap_or_default();
    let name: String = name.chars().map(|c| if c.is_ascii_alphanumeric() || "._-".contains(c) { c } else { '_' }).collect();
    let target = format!("{UPLOADS}/{id}-{name}");
    upload(&cluster, migration, file, &target, &sum, id)?;
    ui.done();

    ui.start("Stopping Coolify");
    // The upgrader goes first, so that no upgrade starts while the others stop.
    let mut order = deployments.clone();
    order.sort_by_key(|(name, _)| !name.ends_with("-upgrader"));
    let restored = stop(&cluster, &order).and_then(|()| {
        ui.done();
        ui.start("Restoring the database");
        let (restore, migrate) = (format!("coolify-restore-{id}"), format!("coolify-restore-migrate-{id}"));
        cluster.create(&job(migration, &restore, &["php", "artisan", "kubernetes:restore", &target], true))?;
        cluster.wait_job(&restore, Duration::from_secs(6 * 3600))?;
        cluster.create(&job(migration, &migrate, &["php", "artisan", "kubernetes:migrate"], false))?;
        cluster
            .wait_job(&migrate, Duration::from_secs(3600))
            .context("The backup was restored, but its migration failed")?;
        ui.done();
        Ok(())
    });

    // Coolify starts again after a failure too.
    if restored.is_err() {
        ui.failed();
    }
    ui.start("Starting Coolify");
    let mut started = Ok(());
    for (name, replicas) in &deployments {
        if let Err(error) = scale(&cluster, name, *replicas) {
            started = Err(error);
        }
    }
    let started = started.and_then(|()| healthy(&cluster));
    match (restored, started) {
        (Ok(()), Ok(())) => {
            ui.done();
            ui.print("\n  The backup is restored. A copy of the database from before is in the backups of Coolify.\n");
            Ok(())
        }
        (Err(error), Ok(())) => {
            ui.done();
            Err(error)
        }
        (Ok(()), Err(error)) => Err(error.context("The backup is restored, but Coolify does not start")),
        (Err(error), Err(start)) => Err(error.context(format!("Coolify does not start: {start:#}"))),
    }
}

fn scale(cluster: &Cluster, name: &str, replicas: u64) -> Result<()> {
    cluster.kubectl(&["-n", NAMESPACE, "scale", &format!("deployment/{name}"), &format!("--replicas={replicas}")])?;
    Ok(())
}

fn stop(cluster: &Cluster, deployments: &[(String, u64)]) -> Result<()> {
    for (name, _) in deployments {
        scale(cluster, name, 0)?;
    }
    // A running job of Coolify can take its time to finish.
    cluster.wait("The stop of Coolify", Duration::from_secs(900), || {
        for (name, _) in deployments {
            let component = name.strip_prefix("coolify-").unwrap_or("web");
            if !cluster
                .list("pods", &format!("app.kubernetes.io/part-of=coolify,app.kubernetes.io/component={component}"))?
                .is_empty()
            {
                return Ok(Some(format!("{name} still runs")));
            }
        }
        Ok(None)
    })
}

fn upload(cluster: &Cluster, migration: &Value, file: &str, target: &str, sum: &str, id: u64) -> Result<()> {
    let pod = format!("coolify-upload-{id}");
    let mut template = migration["spec"]["template"].clone();
    template["spec"]["containers"][0]["command"] = json!(["sleep", "3600"]);
    template["spec"]["restartPolicy"] = "Never".into();
    template["spec"]["activeDeadlineSeconds"] = 3600.into();
    let container = template["spec"]["containers"][0]["name"].as_str().unwrap_or_default().to_owned();
    let object = json!({"apiVersion": "v1", "kind": "Pod", "metadata": {"name": pod, "namespace": NAMESPACE, "labels": template["metadata"]["labels"]}, "spec": template["spec"]});
    cluster.create(&object)?;
    let copied = (|| {
        cluster.kubectl(&["-n", NAMESPACE, "wait", "--for=condition=Ready", &format!("pod/{pod}"), "--timeout=10m"])?;
        let script = format!(
            "set -e; umask 077; mkdir -p \"{BACKUPS}/{UPLOADS}\"; find \"{BACKUPS}/{UPLOADS}\" -type f -mmin +1440 -delete; cat > \"{BACKUPS}/{target}\"; cd {BACKUPS}; sha256sum \"{target}\""
        );
        let source = cluster.system.path(file).display().to_string();
        let answer = cluster.send_file(&["-n", NAMESPACE, "exec", "-i", &pod, "-c", &container, "--", "sh", "-c", &script], &source)?;
        ensure!(answer.split_whitespace().next() == Some(sum), "The backup changed on its way into the cluster. Try again");
        Ok(())
    })();
    let removed = cluster.try_kubectl(&["-n", NAMESPACE, "delete", "pod", &pod, "--now", "--wait=false"])?;
    copied?;
    ensure!(removed.ok, "The pod {pod} cannot be removed: {}", last_lines(&removed.stderr));
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::system::{Input, fake::Fake};

    fn server() -> Fake {
        let server = Fake::new();
        server.write(STATE, "{}", 0o600).unwrap();
        server.write("/root/my backup.dump", "data", 0o600).unwrap();
        server.prints("sha256sum --", "abc  file\n");
        server.prints("exec -i", "abc  file\n");
        server.prints("helm history", r#"[{"revision":1,"status":"deployed"}]"#);
        server.prints("get values", r#"{"owner":"coolifyctl"}"#);
        server.prints("get jobs", r#"{"items":[]}"#);
        server.prints("get pods", r#"{"items":[]}"#);
        server.prints("get deployments", r#"{"items":[]}"#);
        server.prints("get service coolify", r#"{"spec":{"clusterIP":"10.43.0.7","ports":[{"port":80}]}}"#);
        server.prints("get job coolify-restore", r#"{"status":{"conditions":[{"type":"Complete","status":"True"}]}}"#);
        let migration = json!({"kind": "Job", "metadata": {"name": "coolify-migrate-x", "labels": {"a": "b"}}, "spec": {"backoffLimit": 20, "template": {
            "metadata": {"labels": {"c": "d"}}, "spec": {"restartPolicy": "OnFailure", "initContainers": [{"name": "i"}], "containers": [{"name": "migrate", "image": "x", "command": ["php"]}]}}}});
        let deployment = |name: &str, replicas: u64| json!({"kind": "Deployment", "metadata": {"name": name}, "spec": {"replicas": replicas}});
        server.prints(
            "--dry-run=client",
            &json!({"kind": "List", "items": [migration, deployment("coolify", 2), deployment("coolify-worker", 3), deployment("coolify-upgrader", 1)]}).to_string(),
        );
        server
    }

    fn restore(server: &Fake) -> Result<()> {
        run(server, "/root/my backup.dump", &mut Ui::new(STEPS))
    }

    fn at(server: &Fake, part: &str) -> usize {
        server
            .lines()
            .iter()
            .position(|line| line.contains(part))
            .unwrap_or_else(|| panic!("{part}: {:#?}", server.lines()))
    }

    fn created(server: &Fake) -> Vec<Value> {
        server
            .ran
            .borrow()
            .iter()
            .filter(|cmd| cmd.line().ends_with("create -f -"))
            .filter_map(|cmd| if let Input::Text(text) = &cmd.input { serde_json::from_str(text).ok() } else { None })
            .collect()
    }

    #[test]
    fn coolify_stops_restores_migrates_and_starts_with_its_replicas() {
        let server = server();
        restore(&server).unwrap();
        assert!(at(&server, "exec -i") < at(&server, "deployment/coolify-upgrader --replicas=0"));
        assert!(at(&server, "deployment/coolify-upgrader --replicas=0") < at(&server, "deployment/coolify --replicas=0"));
        for part in [
            "deployment/coolify --replicas=2",
            "deployment/coolify-worker --replicas=3",
            "deployment/coolify-upgrader --replicas=1",
        ] {
            assert!(at(&server, part) > at(&server, "get job coolify-restore-migrate"));
        }
        let objects = created(&server);
        assert_eq!(objects.iter().map(|object| object["kind"].as_str().unwrap()).collect::<Vec<_>>(), ["Pod", "Job", "Job"]);
        let command = &objects[1]["spec"]["template"]["spec"]["containers"][0]["command"];
        assert_eq!(command[2], "kubernetes:restore");
        assert!(
            command[3].as_str().unwrap().ends_with("-my_backup.dump") && command[3].as_str().unwrap().starts_with("coolify/restore/"),
            "{command}"
        );
        assert_eq!((&objects[1]["spec"]["backoffLimit"], &objects[2]["spec"]["backoffLimit"]), (&json!(0), &json!(20)));
        assert!(server.ran("delete pod coolify-upload-"));
    }

    #[test]
    fn coolify_starts_again_after_a_failed_restore() {
        let server = server();
        server.prints("get job coolify-restore-1", r#"{"status":{"conditions":[{"type":"Failed","status":"True"}]}}"#);
        server.prints("logs job/", "Nothing was changed. The file is not a backup.\n");
        let error = format!("{:#}", restore(&server).unwrap_err());
        assert!(error.contains("not a backup"), "{error}");
        assert!(server.ran("deployment/coolify-worker --replicas=3"));
        assert_eq!(created(&server).len(), 2);
    }

    #[test]
    fn a_damaged_copy_stops_nothing() {
        let server = server();
        server.prints("exec -i", "other  file\n");
        assert!(restore(&server).unwrap_err().to_string().contains("changed on its way"));
        assert!(!server.ran("--replicas=0") && server.ran("delete pod"));
    }

    #[test]
    fn pods_that_do_not_stop_prevent_the_restore() {
        let server = server();
        server.prints("get pods", r#"{"items":[{}]}"#);
        assert!(format!("{:#}", restore(&server).unwrap_err()).contains("still runs"));
        assert_eq!(created(&server).len(), 1);
        assert!(server.ran("deployment/coolify --replicas=2"));
    }

    #[test]
    fn a_release_of_somebody_else_or_a_missing_file_is_refused() {
        let server_ = server();
        server_.prints("get values", r#"{"owner":"helm"}"#);
        assert!(restore(&server_).is_err() && !server_.ran("--replicas"));
        let server_ = server();
        assert!(run(&server_, "/missing", &mut Ui::new(STEPS)).is_err());
        server_.remove(STATE).unwrap();
        assert!(restore(&server_).unwrap_err().to_string().contains("not installed"));
    }
}
