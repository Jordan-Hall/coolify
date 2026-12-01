//! Installs, repairs and upgrades Coolify on K3s.
use crate::{
    cluster::{Cluster, KUBECONFIG, NAMESPACE, RELEASE},
    k3s::{self, Downloads},
    options::{InstallArgs, Options, RootUser, STATE, Source, saved},
    release,
    system::{Cmd, System},
    ui::Ui,
};
use anyhow::{Context, Result, ensure};
use serde_json::{Map, Value, json};
use std::{fs, path::Path, time::Duration};

pub const ROOT_SECRET: &str = "coolify-root-user";
pub const CA_CONFIG: &str = "coolify-extra-ca";
pub const RECOVERED_SECRET: &str = "coolify-recovered-secrets";
pub const STEPS: usize = 9;
const CHART_DIR: &str = "/usr/local/lib/coolify/chart";
const PROGRAM: &str = "/usr/local/bin/coolifyctl";
const KEYS: &[&str] = &["APP_ID", "APP_KEY", "DB_PASSWORD", "REDIS_PASSWORD", "PUSHER_APP_ID", "PUSHER_APP_KEY", "PUSHER_APP_SECRET"];
const CA_PATHS: &[(&str, &str, &str)] = &[
    ("/usr/local/share/ca-certificates", "coolify-extra-ca.crt", "update-ca-certificates"),
    ("/etc/pki/ca-trust/source/anchors", "coolify-extra-ca.pem", "update-ca-trust"),
    ("/etc/pki/trust/anchors", "coolify-extra-ca.pem", "update-ca-certificates"),
];

/// What `--plan` shows. It changes nothing.
pub fn plan(system: &dyn System, args: &InstallArgs) -> Result<String> {
    let options = Options::resolve(args, system)?;
    let warnings = k3s::check(system)?;
    k3s::arch(system)?;
    let mut text = format!("Coolify {} on K3s {}\n\nSettings\n", release::VERSION, release::K3S_VERSION);
    for (name, setting) in options.settings() {
        let value = if setting.value.is_empty() { "-" } else { &setting.value };
        text += &format!("  {name:<12} {value}  ({})\n", setting.source.name());
    }
    text += &format!("  {:<12} {}\n", "image", options.image());
    text += &format!(
        "  {:<12} {}\n",
        "root user",
        if options.root_user.is_some() {
            "from the environment"
        } else {
            "you create it in the browser"
        }
    );
    text += "\nChanges on this server\n";
    for change in [
        "installs K3s as a service, with etcd and encrypted Secrets".to_owned(),
        format!("writes {}, {STATE}, {PROGRAM} and /usr/local/lib/coolify", k3s::CONFIG),
        "opens an active firewalld or ufw for the networks of the pods".to_owned(),
        format!("installs Coolify with Helm in the namespace {NAMESPACE}"),
    ] {
        text += &format!("  - {change}\n");
    }
    for warning in warnings {
        text += &format!("  ! {warning}\n");
    }
    Ok(text)
}

pub fn run(system: &dyn System, args: &InstallArgs, downloads: Option<Downloads>, program: &Path, ui: &mut Ui) -> Result<()> {
    let cluster = Cluster { system };

    ui.start("Checking the server");
    let options = Options::resolve(args, system)?;
    let before = saved(system)?;
    for warning in k3s::check(system)? {
        ui.warn(warning);
    }
    let downloads = match downloads {
        Some(downloads) => downloads,
        None => Downloads::of(k3s::arch(system)?),
    };
    let ca = read_ca(system, &options)?;
    let kit = options.recovery_kit.as_deref().map(|path| read_kit(system, path)).transpose()?;
    if system.exists(KUBECONFIG) && system.exists(crate::cluster::HELM) {
        // First, because preparing removes the record of a stopped upgrade.
        cluster.refuse_downgrade()?;
        cluster.prepare_release().context("Nothing was changed")?;
        if kit.is_some() {
            ensure!(
                cluster.history()?.is_empty(),
                "Coolify is installed already, so its keys cannot be replaced with a recovery kit"
            );
        }
    }
    ui.done();

    ui.start("Downloading K3s and Helm");
    // From here on, this server belongs to this program. A rerun continues.
    let complete = before.as_ref().is_some_and(|state| state.get("complete") == Some(&Value::Bool(true)));
    if !complete {
        system.write(STATE, &options.state(false), 0o600)?;
    }
    let new_ca = match &ca {
        Some(text) => trust(system, text)?,
        None => false,
    };
    k3s::download(system, &downloads)?;
    ui.done();

    ui.start("Preparing the server");
    for warning in k3s::prepare(system)? {
        ui.warn(warning);
    }
    ui.done();

    ui.start("Installing K3s");
    k3s::install(system)?;
    if new_ca && before.is_some() {
        k3s::restart(system)?;
    }
    ui.done();

    ui.start("Waiting for K3s");
    k3s::wait(&cluster)?;
    ui.done();

    ui.start("Saving the settings");
    cluster.apply(&json!({"apiVersion": "v1", "kind": "Namespace", "metadata": {"name": NAMESPACE, "labels": {"app.kubernetes.io/part-of": "coolify"}}}))?;
    if let Some(text) = &ca {
        cluster.apply(&object("v1", "ConfigMap", CA_CONFIG, "data", json!({"ca.crt": text})))?;
    }
    if let Some(keys) = &kit {
        cluster.apply(&object("v1", "Secret", RECOVERED_SECRET, "stringData", Value::Object(keys.clone())))?;
    }
    let root_secret = root_user(&cluster, options.root_user.as_ref())?;
    let recovered = cluster.get("secret", RECOVERED_SECRET)?.is_some();
    let extra_ca = cluster.get("configmap", CA_CONFIG)?.is_some();
    if options.tls()
        && let Some(warning) = k3s::traefik(&cluster, options.get("acme_email"))?
    {
        ui.warn(warning);
    }
    ui.done();

    ui.start(&format!("Installing Coolify {}", release::VERSION));
    let mut values = options.values(root_secret, extra_ca);
    if recovered {
        values["existingSecret"] = RECOVERED_SECRET.into();
    }
    // Again, because K3s may have been stopped at the first check.
    cluster.refuse_downgrade()?;
    cluster.prepare_release()?;
    let first = cluster.history()?.is_empty();
    helm_upgrade(&cluster, &values)?;
    redirect(&cluster, &options)?;
    ui.done();

    ui.start("Waiting for Coolify");
    healthy(&cluster)?;
    ui.done();

    ui.start("Finishing");
    let bytes = fs::read(program).with_context(|| format!("cannot read {}", program.display()))?;
    crate::system::write_atomic(&system.path(PROGRAM), &bytes, 0o755)?;
    let channel = options.settings().iter().find(|(name, _)| *name == "channel").map(|(_, setting)| setting);
    if let Some(channel) = channel.filter(|channel| matches!(channel.source, Source::Flag | Source::Environment)) {
        let done = cluster.try_kubectl(&[
            "-n",
            NAMESPACE,
            "exec",
            "deployment/coolify",
            "-c",
            "web",
            "--",
            "php",
            "artisan",
            "app:update-channel",
            &channel.value,
        ])?;
        if !done.ok {
            ui.warn(format!("The {} channel could not be set. Set it on the update page", channel.value));
        }
    }
    system.write(STATE, &options.state(true), 0o600)?;
    ui.done();

    summary(system, &options, first, ui);
    Ok(())
}

fn object(api: &str, kind: &str, name: &str, field: &str, data: Value) -> Value {
    json!({"apiVersion": api, "kind": kind, "metadata": {"name": name, "namespace": NAMESPACE, "labels": {"app.kubernetes.io/part-of": "coolify"}}, field: data})
}

fn read_ca(system: &dyn System, options: &Options) -> Result<Option<String>> {
    let setting = options
        .settings()
        .iter()
        .find(|(name, _)| *name == "extra_ca")
        .map(|(_, setting)| setting)
        .filter(|setting| !setting.value.is_empty());
    let Some(setting) = setting else { return Ok(None) };
    match system.read(&setting.value) {
        Some(text) => {
            ensure!(text.contains("-----BEGIN CERTIFICATE-----"), "{} has no PEM certificate", setting.value);
            ensure!(!text.contains("PRIVATE KEY"), "{} has a private key. Use a file with certificates only", setting.value);
            Ok(Some(text))
        }
        // The cluster has the certificates of the first run.
        None if setting.source == Source::Saved => Ok(None),
        None => anyhow::bail!("{} cannot be read", setting.value),
    }
}

/// The server pulls images with these certificates. Returns true after a change.
fn trust(system: &dyn System, text: &str) -> Result<bool> {
    for (directory, name, command) in CA_PATHS {
        let path = format!("{directory}/{name}");
        if system.exists(directory) {
            if system.read(&path).as_deref() == Some(text) {
                return Ok(false);
            }
            system.write(&path, text, 0o644)?;
            system.run(&Cmd::new([*command]))?;
            return Ok(true);
        }
    }
    anyhow::bail!("This server has no directory for extra certificates. Install the package ca-certificates")
}

fn read_kit(system: &dyn System, path: &str) -> Result<Map<String, Value>> {
    let text = system.read(path).with_context(|| format!("{path} cannot be read"))?;
    let kit: Value = serde_json::from_str(&text).ok().with_context(|| format!("{path} is not a recovery kit"))?;
    let keys = kit["keys"].as_object().with_context(|| format!("{path} is not a recovery kit"))?;
    for key in KEYS {
        ensure!(keys.get(*key).and_then(Value::as_str).is_some_and(|value| !value.is_empty()), "{path} has no {key}");
    }
    Ok(keys.clone())
}

/// True when the chart must use the Secret of the root user.
fn root_user(cluster: &Cluster, user: Option<&RootUser>) -> Result<bool> {
    let exists = cluster.get("secret", ROOT_SECRET)?.is_some();
    if let Some(user) = user.filter(|_| !exists) {
        let data = json!({"username": user.name, "email": user.email, "password": user.password});
        cluster.apply(&object("v1", "Secret", ROOT_SECRET, "stringData", data))?;
        return Ok(true);
    }
    Ok(exists)
}

fn helm_upgrade(cluster: &Cluster, values: &Value) -> Result<()> {
    let system = cluster.system;
    let chart = system.path(CHART_DIR);
    if chart.exists() {
        fs::remove_dir_all(&chart)?;
    }
    for (name, text) in release::CHART {
        let text = if *name == "Chart.yaml" { chart_yaml(text) } else { (*text).to_owned() };
        system.write(&format!("{CHART_DIR}/{name}"), &text, 0o644)?;
    }
    let file = "/etc/coolify/values.json";
    system.write(file, &values.to_string(), 0o600)?;
    let (chart, file) = (chart.display().to_string(), system.path(file).display().to_string());
    cluster.helm(&[
        "upgrade",
        RELEASE,
        &chart,
        "--install",
        "--reset-then-reuse-values",
        "--values",
        &file,
        "--server-side=true",
        "--force-conflicts",
        "--history-max",
        "10",
    ])?;
    Ok(())
}

fn chart_yaml(text: &str) -> String {
    let line = |line: &str| match line.split_once(':').map(|(name, _)| name) {
        Some("version") => format!("version: {}", release::VERSION),
        Some("appVersion") => format!("appVersion: \"{}\"", release::VERSION),
        _ => line.to_owned(),
    };
    text.lines().map(line).collect::<Vec<_>>().join("\n") + "\n"
}

/// http:// of the dashboard goes to https://. Other hosts of Traefik do not change.
fn redirect(cluster: &Cluster, options: &Options) -> Result<()> {
    if !options.tls() {
        cluster.kubectl(&[
            "-n",
            NAMESPACE,
            "delete",
            "ingressroutes.traefik.io,middlewares.traefik.io",
            "coolify-https",
            "--ignore-not-found",
        ])?;
        return Ok(());
    }
    cluster.apply(&object(
        "traefik.io/v1alpha1",
        "Middleware",
        "coolify-https",
        "spec",
        json!({"redirectScheme": {"scheme": "https", "permanent": true}}),
    ))?;
    let route = json!({"kind": "Rule", "match": format!("Host(`{}`)", options.host()), "middlewares": [{"name": "coolify-https"}], "services": [{"kind": "TraefikService", "name": "noop@internal"}]});
    cluster.apply(&object(
        "traefik.io/v1alpha1",
        "IngressRoute",
        "coolify-https",
        "spec",
        json!({"entryPoints": ["web"], "routes": [route]}),
    ))
}

/// Waits until every Deployment runs this version and the dashboard answers.
pub fn healthy(cluster: &Cluster) -> Result<()> {
    let waited = cluster.wait("The start of Coolify", Duration::from_secs(1200), || {
        for workload in cluster.list("deployments", "app.kubernetes.io/part-of=coolify")? {
            let name = workload["metadata"]["name"].as_str().unwrap_or_default().to_owned();
            let number = |value: &Value| value.as_u64().unwrap_or(0);
            let (status, wanted) = (&workload["status"], workload["spec"]["replicas"].as_u64().unwrap_or(1));
            let current = status["observedGeneration"] == workload["metadata"]["generation"];
            if !current || number(&status["updatedReplicas"]) < wanted || number(&status["availableReplicas"]) < wanted || number(&status["replicas"]) > wanted {
                return Ok(Some(format!("{name} is not ready")));
            }
        }
        let service = cluster.get("service", "coolify")?.context("The Service coolify does not exist")?;
        let address = service["spec"]["clusterIP"].as_str().unwrap_or_default().to_owned();
        let port = service["spec"]["ports"][0]["port"].as_u64().unwrap_or(0);
        let host = if address.contains(':') { format!("[{address}]") } else { address };
        cluster.system.run(&Cmd::new([
            "curl",
            "-fsS",
            "--noproxy",
            "*",
            "--max-time",
            "10",
            &format!("http://{host}:{port}/api/health"),
        ]))?;
        Ok(None)
    });
    waited.map_err(|error| {
        let pods = cluster.list("pods", "app.kubernetes.io/part-of=coolify").unwrap_or_default();
        let reasons: Vec<_> = pods.iter().flat_map(reasons).collect();
        if reasons.is_empty() { error } else { error.context(reasons.join("\n")) }
    })
}

/// Why the containers of a pod do not run.
fn reasons(pod: &Value) -> Vec<String> {
    let name = pod["metadata"]["name"].as_str().unwrap_or_default();
    ["initContainerStatuses", "containerStatuses"]
        .iter()
        .filter_map(|kind| pod["status"][*kind].as_array())
        .flatten()
        .filter_map(|status| {
            let waiting = &status["state"]["waiting"];
            let reason = waiting["reason"].as_str().filter(|reason| !matches!(*reason, "PodInitializing" | "ContainerCreating"))?;
            Some(format!("{name}: {reason} {}", waiting["message"].as_str().unwrap_or_default()).trim().to_owned())
        })
        .collect()
}

/// The keys without which a backup cannot be used. The file is for the owner only.
pub fn recovery_kit(system: &dyn System, output: &str) -> Result<()> {
    let cluster = Cluster { system };
    ensure!(system.exists(STATE), "Coolify is not installed on K3s on this server");
    let mut secret = cluster.get("secret", RECOVERED_SECRET)?;
    if secret.is_none() {
        secret = cluster.get("secret", "coolify-secrets")?;
    }
    let secret = secret.context("The keys of Coolify do not exist in this cluster")?;
    let mut keys = Map::new();
    for key in KEYS {
        let value = secret["data"][*key].as_str().with_context(|| format!("The keys of Coolify have no {key}"))?;
        let value = String::from_utf8(decode(value)?)?;
        keys.insert((*key).to_owned(), value.into());
    }
    let token = system.read("/var/lib/rancher/k3s/server/token").unwrap_or_default();
    let kit = json!({"coolify": release::VERSION, "keys": keys, "k3s_token": token.trim()});
    system.write(output, &format!("{kit:#}\n"), 0o600)
}

/// Base64 of a Secret.
fn decode(text: &str) -> Result<Vec<u8>> {
    let (mut bytes, mut buffer, mut bits) = (Vec::new(), 0u32, 0);
    for byte in text.trim_end_matches('=').bytes() {
        let value = match byte {
            b'A'..=b'Z' => byte - b'A',
            b'a'..=b'z' => byte - b'a' + 26,
            b'0'..=b'9' => byte - b'0' + 52,
            b'+' => 62,
            b'/' => 63,
            _ => anyhow::bail!("The Secret cannot be read"),
        };
        buffer = buffer << 6 | u32::from(value);
        bits += 6;
        if bits >= 8 {
            bits -= 8;
            bytes.push((buffer >> bits & 0xff) as u8);
        }
    }
    Ok(bytes)
}

/// The worker pod opens the time window for the first registration when it starts.
fn root_account_hint() -> String {
    format!("  ! Create the root account within 10 minutes. If the time ends, run\n    k3s kubectl -n {NAMESPACE} rollout restart deployment/coolify-worker")
}

fn summary(system: &dyn System, options: &Options, first: bool, ui: &Ui) {
    ui.print(&format!("\n  {}  Done in {}\n", ui.bold("Coolify is ready!"), ui.elapsed()));
    if options.host().is_empty() {
        for (label, flag) in [("Public IPv4", "-4"), ("Public IPv6", "-6")] {
            let found = system.output(&Cmd::new(["curl", flag, "-fsS", "--max-time", "5", "https://ifconfig.io"]));
            if let Some(ip) = found
                .ok()
                .filter(|output| output.ok)
                .and_then(|output| output.stdout.trim().parse::<std::net::IpAddr>().ok())
            {
                ui.print(&format!("  {label}   {}", ui.bold(&format!("http://{}", std::net::SocketAddr::new(ip, 8000)))));
            }
        }
        let ips = system
            .output(&Cmd::new(["hostname", "-I"]))
            .ok()
            .filter(|output| output.ok)
            .map(|output| output.stdout)
            .unwrap_or_default();
        // The networks of the pods are not useful for a browser.
        let pods = system.read(k3s::CONFIG).unwrap_or_default();
        let pods = pods
            .lines()
            .find_map(|line| line.strip_prefix("cluster-cidr: "))
            .and_then(|network| network.strip_suffix("0.0/16"))
            .unwrap_or("10.42.")
            .to_owned();
        for ip in ips
            .split_whitespace()
            .filter(|ip| !ip.starts_with(&pods))
            .filter_map(|ip| ip.parse::<std::net::IpAddr>().ok())
        {
            ui.print(&format!("  Private IP    http://{}", std::net::SocketAddr::new(ip, 8000)));
        }
    } else {
        ui.print(&format!(
            "  Dashboard     {}",
            ui.bold(&format!("{}://{}", if options.tls() { "https" } else { "http" }, options.host()))
        ));
    }
    if first && options.root_user.is_none() {
        ui.print(&format!(
            "
{}",
            root_account_hint()
        ));
    }
    ui.print("\n  ! Save the keys of this installation to a safe place outside this server:\n    coolifyctl recovery-kit --output FILE\n");
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::{
        k3s::tests::{downloads, server as base},
        system::{Input, Output, fake::Fake},
    };
    use std::cell::RefCell;
    use std::rc::Rc;

    const PEM: &str = "-----BEGIN CERTIFICATE-----\nAA==\n-----END CERTIFICATE-----\n";

    /// A server on which every step succeeds, with a small API server that keeps what is applied.
    pub fn server() -> Fake {
        let server = base();
        server.fails("helm history", "Error: release: not found");
        server.prints("get nodes", r#"{"items":[{"status":{"conditions":[{"type":"Ready","status":"True"}]}}]}"#);
        let one = |name: &str| json!({"metadata": {"name": name}, "status": {"availableReplicas": 1}});
        server.prints(
            "-n kube-system get deployments",
            &json!({"items": (["coredns", "local-path-provisioner", "metrics-server", "traefik"].map(one))}).to_string(),
        );
        server.prints("-n coolify-system get deployments", r#"{"items":[{"metadata":{"name":"coolify","generation":2},"spec":{"replicas":1},"status":{"observedGeneration":2,"replicas":1,"updatedReplicas":1,"availableReplicas":1}}]}"#);
        server.prints("get service coolify", r#"{"spec":{"clusterIP":"10.43.0.7","ports":[{"port":80}]}}"#);
        let kept: Rc<RefCell<Vec<Value>>> = Rc::default();
        server.answer(move |cmd| {
            if let Input::Text(text) = &cmd.input {
                kept.borrow_mut().push(serde_json::from_str(text).ok()?);
            }
            let [.., "get", kind, name, "--ignore-not-found", "-o", "json"] = cmd.args.iter().map(String::as_str).collect::<Vec<_>>()[..] else {
                return None;
            };
            let kept = kept.borrow();
            let found = kept
                .iter()
                .find(|object| object["kind"].as_str().unwrap_or_default().to_lowercase() == kind && object["metadata"]["name"] == name)?;
            Some(Output {
                ok: true,
                stdout: found.to_string(),
                stderr: String::new(),
            })
        });
        server.write("/installer", "program", 0o755).unwrap();
        server
    }

    pub fn install(server: &Fake, args: &InstallArgs) -> Result<()> {
        run(server, args, Some(downloads()), &server.path("/installer"), &mut Ui::new(STEPS))
    }

    fn values(server: &Fake) -> Value {
        serde_json::from_str(&server.read("/etc/coolify/values.json").unwrap()).unwrap()
    }

    fn applied(server: &Fake, kind: &str) -> Option<Value> {
        let texts = server
            .ran
            .borrow()
            .iter()
            .filter_map(|cmd| {
                if let Input::Text(text) = &cmd.input {
                    serde_json::from_str::<Value>(text).ok()
                } else {
                    None
                }
            })
            .collect::<Vec<_>>();
        texts.into_iter().find(|object| object["kind"] == kind)
    }

    #[test]
    fn a_fresh_server_gets_coolify() {
        let server = server();
        install(&server, &InstallArgs::default()).unwrap();
        let lines = server.lines();
        let at = |part: &str| lines.iter().position(|line| line.contains(part)).unwrap_or_else(|| panic!("{part}: {lines:#?}"));
        assert!(at("k3s-install.sh server") < at("get nodes") && at("get nodes") < at("helm upgrade coolify") && at("helm upgrade coolify") < at("10.43.0.7:80/api/health"));
        let upgrade = server.find("helm upgrade coolify").line();
        for part in [
            "--install",
            "--reset-then-reuse-values",
            "--server-side=true",
            "--force-conflicts",
            "--namespace coolify-system",
        ] {
            assert!(upgrade.contains(part), "{upgrade}");
        }
        assert_eq!(server.read(PROGRAM).unwrap(), "program");
        assert!(server.read(STATE).unwrap().contains("\"complete\": true"));
        assert!(server.exists("/usr/local/lib/coolify/chart/templates/web.yaml"));
        assert!(!server.ran("docker") && !server.exists("/data/coolify"));
    }

    #[test]
    fn the_chart_has_the_version_of_this_program() {
        assert_eq!(
            chart_yaml("name: coolify\nversion: 1.2.3\nappVersion: \"1\"\n"),
            format!("name: coolify\nversion: {v}\nappVersion: \"{v}\"\n", v = release::VERSION)
        );
    }

    #[test]
    fn the_state_proves_the_owner_before_the_first_change() {
        let server = server();
        server.fails("curl", "no network");
        assert!(install(&server, &InstallArgs::default()).is_err());
        assert!(server.read(STATE).unwrap().contains("\"complete\": false"));
        // The second run is not refused, although K3s is on the server by now.
        server.write("/usr/local/bin/k3s", "half", 0o755).unwrap();
        let again = self::server();
        again.write(STATE, &server.read(STATE).unwrap(), 0o600).unwrap();
        again.write("/usr/local/bin/k3s", "half", 0o755).unwrap();
        install(&again, &InstallArgs::default()).unwrap();
        assert_eq!(again.read("/usr/local/bin/k3s").unwrap(), "k3s program");
    }

    #[test]
    fn a_refused_server_is_not_changed() {
        let server = server();
        server.write("/etc/kubernetes/kubelet.conf", "", 0o600).unwrap();
        assert!(install(&server, &InstallArgs::default()).is_err());
        assert!(!server.exists(STATE) && !server.ran("curl"));
    }

    #[test]
    fn a_restart_of_the_worker_opens_the_registration_again() {
        let hint = root_account_hint();
        assert!(hint.ends_with("k3s kubectl -n coolify-system rollout restart deployment/coolify-worker"), "{hint}");
    }

    #[test]
    fn the_root_user_is_never_an_argument_and_never_replaced() {
        let mut server = server();
        server.vars.insert("ROOT_USER_EMAIL".into(), "a@x.test".into());
        server.vars.insert("ROOT_USER_PASSWORD".into(), "hunter2".into());
        install(&server, &InstallArgs::default()).unwrap();
        assert!(!server.lines().iter().any(|line| line.contains("hunter2")));
        assert!(!server.read("/etc/coolify/values.json").unwrap().contains("hunter2"));
        assert_eq!(
            applied(&server, "Secret").unwrap()["stringData"],
            json!({"username": "Root User", "email": "a@x.test", "password": "hunter2"})
        );
        assert_eq!(values(&server)["rootUser"]["existingSecret"], ROOT_SECRET);
        server.ran.borrow_mut().clear();
        server.vars.insert("ROOT_USER_PASSWORD".into(), "other".into());
        install(&server, &InstallArgs::default()).unwrap();
        assert!(applied(&server, "Secret").is_none());
    }

    #[test]
    fn a_domain_gets_https_and_a_redirect_for_that_host_only() {
        let server = server();
        install(
            &server,
            &InstallArgs {
                domain: Some("c.test".into()),
                ..Default::default()
            },
        )
        .unwrap();
        assert_eq!(applied(&server, "IngressRoute").unwrap()["spec"]["routes"][0]["match"], "Host(`c.test`)");
        assert!(applied(&server, "HelmChartConfig").is_some());
        let plain = self::server();
        install(
            &plain,
            &InstallArgs {
                domain: Some("http://c.test".into()),
                ..Default::default()
            },
        )
        .unwrap();
        assert!(applied(&plain, "IngressRoute").is_none() && applied(&plain, "HelmChartConfig").is_none());
        assert!(plain.ran("delete ingressroutes.traefik.io,middlewares.traefik.io coolify-https --ignore-not-found"));
    }

    #[test]
    fn extra_certificates_are_trusted_by_the_server_and_by_coolify() {
        let server = server();
        server.write("/ca.pem", PEM, 0o644).unwrap();
        fs::create_dir_all(server.path("/usr/local/share/ca-certificates")).unwrap();
        let args = InstallArgs {
            extra_ca: Some("/ca.pem".into()),
            ..Default::default()
        };
        install(&server, &args).unwrap();
        let lines = server.lines();
        let trust = lines.iter().position(|line| line == "update-ca-certificates").unwrap();
        assert!(trust < lines.iter().position(|line| line.starts_with("curl")).unwrap());
        assert_eq!(values(&server)["extraCa"]["configMap"], CA_CONFIG);
        // The file may be gone in a later run.
        server.remove("/ca.pem").unwrap();
        install(&server, &InstallArgs::default()).unwrap();
        assert_eq!(values(&server)["extraCa"]["configMap"], CA_CONFIG);
        assert!(!server.ran("systemctl restart"));
        server.write("/ca.pem", &format!("{PEM}{PEM}"), 0o644).unwrap();
        install(&server, &args).unwrap();
        assert!(server.ran("systemctl restart k3s"));
    }

    #[test]
    fn a_wrong_certificate_file_is_refused() {
        for text in ["nothing", &format!("{PEM}-----BEGIN PRIVATE KEY-----")] {
            let server = server();
            server.write("/ca.pem", text, 0o644).unwrap();
            assert!(
                install(
                    &server,
                    &InstallArgs {
                        extra_ca: Some("/ca.pem".into()),
                        ..Default::default()
                    }
                )
                .is_err()
            );
            assert!(!server.exists(STATE));
        }
    }

    fn kit() -> Map<String, Value> {
        KEYS.iter().map(|key| ((*key).to_owned(), Value::from(format!("value of {key}")))).collect()
    }

    #[test]
    fn a_recovery_kit_continues_with_its_keys() {
        let server = server();
        server.write("/kit", &json!({"keys": kit()}).to_string(), 0o600).unwrap();
        let args = InstallArgs {
            recovery_kit: Some("/kit".into()),
            ..Default::default()
        };
        install(&server, &args).unwrap();
        assert_eq!(values(&server)["existingSecret"], RECOVERED_SECRET);
        server.write(KUBECONFIG, "", 0o600).unwrap();
        server.prints("helm history", r#"[{"revision":1,"status":"deployed"}]"#);
        server.prints("get values", r#"{"owner":"coolifyctl"}"#);
        server.prints("get jobs", r#"{"items":[]}"#);
        assert!(install(&server, &args).unwrap_err().to_string().contains("installed already"));
        let damaged = self::server();
        damaged.write("/kit", r#"{"keys":{"APP_ID":"x"}}"#, 0o600).unwrap();
        assert!(install(&damaged, &args).unwrap_err().to_string().contains("APP_KEY"));
    }

    #[test]
    fn the_recovery_kit_of_one_server_works_on_another() {
        let first = server();
        first.write(STATE, "{}", 0o600).unwrap();
        // "value of APP_ID" and so on, in base64.
        let encoded = "dmFsdWU=";
        let data: Map<String, Value> = KEYS.iter().map(|key| ((*key).to_owned(), encoded.into())).collect();
        first.prints("get secret coolify-secrets", &json!({"data": data}).to_string());
        first.write("/var/lib/rancher/k3s/server/token", "token\n", 0o600).unwrap();
        recovery_kit(&first, "/root/kit").unwrap();
        use std::os::unix::fs::PermissionsExt;
        assert_eq!(fs::metadata(first.path("/root/kit")).unwrap().permissions().mode() & 0o777, 0o600);
        let second = server();
        second.write("/kit", &first.read("/root/kit").unwrap(), 0o600).unwrap();
        install(
            &second,
            &InstallArgs {
                recovery_kit: Some("/kit".into()),
                ..Default::default()
            },
        )
        .unwrap();
        assert_eq!(applied(&second, "Secret").unwrap()["stringData"]["APP_KEY"], "value");
    }

    #[test]
    fn a_version_that_the_dashboard_installed_is_not_downgraded() {
        for (history, values) in [
            (r#"[{"revision":1,"status":"deployed","app_version":"9.0.0"}]"#, r#"{"owner":"coolifyctl"}"#),
            (
                r#"[{"revision":1,"status":"deployed","app_version":"0.0.0"},{"revision":2,"status":"failed","app_version":"9.0.0"}]"#,
                r#"{"owner":"coolifyctl"}"#,
            ),
            (
                r#"[{"revision":1,"status":"deployed","app_version":"0.0.0"},{"revision":2,"status":"pending-upgrade","app_version":"9.0.0"}]"#,
                r#"{"owner":"coolifyctl"}"#,
            ),
            (
                r#"[{"revision":1,"status":"deployed","app_version":"0.0.0"}]"#,
                r#"{"owner":"coolifyctl","image":{"tag":"9.0.0"}}"#,
            ),
        ] {
            for running in [true, false] {
                let server = server();
                server.write(STATE, r#"{"version":"0.0.0"}"#, 0o600).unwrap();
                if running {
                    server.write(KUBECONFIG, "", 0o600).unwrap();
                    server.write(crate::cluster::HELM, "", 0o755).unwrap();
                }
                server.prints("helm history", history);
                server.prints("get values", values);
                server.prints("get jobs", r#"{"items":[]}"#);
                server.prints("get secret sh.helm", r#"{"metadata":{"creationTimestamp":"2020-01-01T00:00:00Z"}}"#);
                assert!(install(&server, &InstallArgs::default()).unwrap_err().to_string().contains("9.0.0 is installed"));
                assert!(!server.ran("helm upgrade"));
                assert!(!server.ran("delete secret"));
                assert_eq!(server.ran("curl"), !running);
            }
        }
    }

    #[test]
    fn base64_is_read() {
        for (text, bytes) in [("", "".as_bytes()), ("YQ==", b"a"), ("YWI=", b"ab"), ("YWJj", b"abc"), ("+/8=", &[0xfb, 0xff])] {
            assert_eq!(decode(text).unwrap(), bytes);
        }
        assert!(decode("a b").is_err());
    }

    #[test]
    fn a_pod_that_cannot_start_tells_why() {
        let server = server();
        server.prints(
            "-n coolify-system get deployments",
            r#"{"items":[{"metadata":{"name":"coolify","generation":1},"status":{}}]}"#,
        );
        server.prints(
            "get pods",
            r#"{"items":[{"metadata":{"name":"coolify-1"},"status":{"containerStatuses":[{"state":{"waiting":{"reason":"ImagePullBackOff","message":"no such image"}}}]}}]}"#,
        );
        let error = format!("{:#}", install(&server, &InstallArgs::default()).unwrap_err());
        assert!(
            error.contains("coolify-1: ImagePullBackOff no such image") && error.contains("coolify is not ready"),
            "{error}"
        );
        assert!(server.read(STATE).unwrap().contains("\"complete\": false"));
    }

    #[test]
    fn the_channel_is_set_only_when_it_was_chosen() {
        let server = server();
        install(&server, &InstallArgs::default()).unwrap();
        assert!(!server.ran("app:update-channel"));
        install(
            &server,
            &InstallArgs {
                preview: true,
                ..Default::default()
            },
        )
        .unwrap();
        assert!(server.ran("app:update-channel preview"));
    }

    #[test]
    fn a_plan_shows_the_source_of_every_setting_and_changes_nothing() {
        let mut server = server();
        server.vars.insert("COOLIFY_DOMAIN".into(), "env.test".into());
        server.vars.insert("ROOT_USER_EMAIL".into(), "a@x.test".into());
        server.vars.insert("ROOT_USER_PASSWORD".into(), "hunter2".into());
        let text = plan(
            &server,
            &InstallArgs {
                runtime: Some("k3s".into()),
                ..Default::default()
            },
        )
        .unwrap();
        for part in ["k3s  (flag)", "env.test  (environment)", "stable  (default)"] {
            assert!(text.contains(part), "{text}");
        }
        assert!(!text.contains("hunter2"));
        assert!(!server.exists(STATE) && !server.ran("curl") && !server.ran("modprobe") && !server.exists("/usr/local/lib/coolify"));
    }
}
