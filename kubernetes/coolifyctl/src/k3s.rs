//! K3s on this server: checks, downloads, settings and installation.
use crate::{
    cluster::{Cluster, HELM, K3S},
    options::STATE,
    release::{self, Arch, Download},
    system::{Cmd, System},
};
use anyhow::{Context, Result, bail, ensure};
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::{fs, io::Read, time::Duration};

pub const CONFIG: &str = "/etc/rancher/k3s/config.yaml";
const INSTALLER: &str = "/usr/local/lib/coolify/k3s-install.sh";
const PORTS: &[u16] = &[80, 443, 2379, 2380, 6001, 6002, 6443, 7443, 8000, 10250];
const MIN_MEMORY_KB: u64 = 1_700_000;
const MIN_DISK_KB: u64 = 10_000_000;

/// What this release downloads. Tests use their own files.
pub struct Downloads {
    pub k3s: Download,
    pub helm: Download,
    pub installer: Download,
}

impl Downloads {
    pub fn of(arch: Arch) -> Self {
        Self {
            k3s: arch.k3s(),
            helm: arch.helm(),
            installer: release::k3s_installer(),
        }
    }
}

/// Stops before any change when this server cannot have Coolify on K3s. Returns warnings.
pub fn check(system: &dyn System) -> Result<Vec<String>> {
    ensure!(system.run(&Cmd::new(["id", "-u"]))?.trim() == "0", "Run this as root");
    ensure!(system.exists("/run/systemd/system") || system.exists("/sbin/openrc-run"), "K3s needs systemd or OpenRC");
    let installed = system.exists(STATE);
    ensure!(
        installed || !system.exists("/data/coolify/source/.env"),
        "Coolify runs on Docker on this server. Run the install script without --runtime to upgrade it"
    );
    if !installed {
        for (path, name) in [
            ("/etc/rancher/k3s/k3s.yaml", "K3s"),
            ("/var/lib/rancher/k3s/server", "K3s"),
            (K3S, "K3s"),
            ("/etc/rancher/rke2", "RKE2"),
            ("/var/lib/rancher/rke2", "RKE2"),
            ("/etc/kubernetes/kubelet.conf", "Kubernetes"),
            ("/var/lib/k0s", "k0s"),
            ("/var/snap/microk8s", "MicroK8s"),
        ] {
            ensure!(
                !system.exists(path),
                "{name} is on this server ({path}), so nothing was changed. Install Coolify in that cluster with:\n  helm install coolify {} --version {} --namespace coolify-system --create-namespace",
                release::CHART_ADDRESS,
                release::VERSION
            );
        }
        let used: Vec<_> = PORTS.iter().filter(|port| listening(system).contains(port)).map(ToString::to_string).collect();
        ensure!(used.is_empty(), "Other programs use the ports {}. Stop them first", used.join(", "));
    }
    let memory = system
        .read("/proc/meminfo")
        .and_then(|text| number_after(&text, "MemTotal:"))
        .context("The memory size cannot be read")?;
    ensure!(memory >= MIN_MEMORY_KB, "This server has {} MB memory. Coolify needs 2 GB", memory / 1000);
    let disk = system.run(&Cmd::new(["df", "-Pk", "/var/lib"]))?;
    let free: u64 = disk
        .lines()
        .nth(1)
        .and_then(|line| line.split_whitespace().nth(3))
        .and_then(|free| free.parse().ok())
        .context("The free disk space cannot be read")?;
    ensure!(installed || free >= MIN_DISK_KB, "/var/lib has {} MB free. Coolify needs 10 GB", free / 1000);
    let mut warnings = Vec::new();
    if memory < 3_600_000 {
        warnings.push(format!("{} MB memory is little. 4 GB or more is better", memory / 1000));
    }
    if free < 30_000_000 {
        warnings.push(format!("{} GB free disk space is little. 30 GB or more is better", free / 1_000_000));
    }
    Ok(warnings)
}

fn number_after(text: &str, name: &str) -> Option<u64> {
    text.lines().find_map(|line| line.strip_prefix(name))?.split_whitespace().next()?.parse().ok()
}

/// The TCP ports that programs listen on. Read from /proc, so no package is necessary.
fn listening(system: &dyn System) -> Vec<u16> {
    ["/proc/net/tcp", "/proc/net/tcp6"]
        .iter()
        .filter_map(|path| system.read(path))
        .flat_map(|text| {
            let port = |line: &str| {
                let mut fields = line.split_whitespace().skip(1);
                let (local, state) = (fields.next()?, fields.nth(1)?);
                (state == "0A").then(|| u16::from_str_radix(local.rsplit_once(':')?.1, 16).ok()).flatten()
            };
            text.lines().filter_map(port).collect::<Vec<_>>()
        })
        .collect()
}

pub fn arch(system: &dyn System) -> Result<Arch> {
    let machine = system.run(&Cmd::new(["uname", "-m"]))?;
    Arch::from_machine(machine.trim()).with_context(|| format!("Coolify does not run on {}. Use a server with amd64 or arm64", machine.trim()))
}

fn sha256(bytes: &[u8]) -> String {
    Sha256::digest(bytes).iter().map(|byte| format!("{byte:02x}")).collect()
}

/// The content of a download with a fixed checksum.
fn fetch(system: &dyn System, download: &Download) -> Result<Vec<u8>> {
    let path = "/usr/local/lib/coolify/download.part";
    let file = system.path(path);
    fs::create_dir_all(file.parent().context("no directory")?)?;
    system.remove(path)?;
    let target = file.display().to_string();
    system.run(&Cmd::new([
        "curl",
        "-fsSL",
        "--proto",
        "=https",
        "--tlsv1.2",
        "--retry",
        "5",
        "--retry-all-errors",
        "--connect-timeout",
        "20",
        "-o",
        &target,
        "--",
        &download.url,
    ]))?;
    let bytes = fs::read(&file).with_context(|| format!("{} was not downloaded", download.url))?;
    system.remove(path)?;
    let found = sha256(&bytes);
    ensure!(
        found == download.sha256,
        "{} is not the expected file: its checksum is {found}, not {}. Nothing was installed from it",
        download.url,
        download.sha256
    );
    Ok(bytes)
}

fn write_binary(system: &dyn System, path: &str, bytes: &[u8]) -> Result<()> {
    crate::system::write_atomic(&system.path(path), bytes, 0o755)
}

/// The program `helm` of its archive.
fn unpack_helm(archive: &[u8]) -> Result<Vec<u8>> {
    let mut archive = tar::Archive::new(flate2::read::GzDecoder::new(archive));
    for entry in archive.entries()? {
        let mut entry = entry?;
        if entry.path()?.file_name().is_some_and(|name| name == "helm") {
            let mut bytes = Vec::new();
            entry.read_to_end(&mut bytes)?;
            return Ok(bytes);
        }
    }
    bail!("The Helm archive has no program")
}

/// The version of K3s on this server, when it is installed.
fn installed_version(system: &dyn System) -> Option<String> {
    if !system.exists(K3S) {
        return None;
    }
    let output = system.output(&Cmd::new([K3S, "--version"])).ok().filter(|output| output.ok)?;
    output.stdout.split_whitespace().nth(2).map(str::to_owned)
}

/// Downloads what is not there yet. A newer K3s of the admin stays.
pub fn download(system: &dyn System, downloads: &Downloads) -> Result<()> {
    let newer = installed_version(system).is_some_and(|version| release::compare(&version, release::K3S_VERSION).is_gt());
    if !newer && file_sha(system, K3S).as_deref() != Some(downloads.k3s.sha256) {
        write_binary(system, K3S, &fetch(system, &downloads.k3s)?)?;
    }
    if file_sha(system, INSTALLER).as_deref() != Some(downloads.installer.sha256) {
        write_binary(system, INSTALLER, &fetch(system, &downloads.installer)?)?;
    }
    let version = system
        .output(&Cmd::new([HELM, "version", "--short"]))
        .ok()
        .filter(|output| output.ok)
        .map(|output| output.stdout);
    if !system.exists(HELM) || !version.is_some_and(|version| version.starts_with(&format!("{}+", release::HELM_VERSION))) {
        write_binary(system, HELM, &unpack_helm(&fetch(system, &downloads.helm)?)?)?;
    }
    Ok(())
}

fn file_sha(system: &dyn System, path: &str) -> Option<String> {
    fs::read(system.path(path)).ok().map(|bytes| sha256(&bytes))
}

/// IPv4 networks of this server as (address, prefix length), without the default route.
fn routes(system: &dyn System) -> Vec<(u32, u32)> {
    let hex = |text: &str| u32::from_str_radix(text, 16).ok().map(u32::swap_bytes);
    let route = |line: &str| {
        let fields: Vec<_> = line.split_whitespace().collect();
        Some((hex(fields.get(1)?)?, hex(fields.get(7)?)?.leading_ones()))
    };
    system
        .read("/proc/net/route")
        .unwrap_or_default()
        .lines()
        .skip(1)
        .filter_map(route)
        .filter(|(_, length)| *length > 0)
        .collect()
}

/// Networks for pods and Services that this server does not use yet.
fn free_networks(system: &dyn System) -> Result<(String, String, bool)> {
    let routes = routes(system);
    let uses = |second: u32, widest: u32| {
        let network = 10 << 24 | second << 16;
        routes.iter().any(|(address, length)| {
            let mask = u32::MAX << (32 - (*length).min(16));
            *length >= widest && address & mask == network & mask
        })
    };
    let pairs = [42, 52, 62, 72, 82, 92, 142, 152, 162, 172];
    // A route to a whole range such as 10.0.0.0/8 covers every pair. Then use the pair without a more exact route.
    for widest in [1, 13] {
        if let Some(first) = pairs.iter().find(|second| !uses(**second, widest) && !uses(**second + 1, widest)) {
            return Ok((format!("10.{first}.0.0/16"), format!("10.{}.0.0/16", first + 1), widest > 1));
        }
    }
    bail!("Every network that K3s can use is taken. Remove a route to 10.0.0.0/8 networks of this server")
}

/// Writes the settings of K3s and opens the firewall for pods. An existing file stays as it is.
pub fn prepare(system: &dyn System) -> Result<Vec<String>> {
    let mut warnings = Vec::new();
    if !system.exists(CONFIG) {
        let (pods, services, overlap) = free_networks(system)?;
        if overlap {
            warnings.push(format!(
                "Pods use {pods} and Services use {services}. This server cannot reach other servers in these networks"
            ));
        }
        let wireguard = system.succeeds(&Cmd::new(["modprobe", "wireguard"]));
        if !wireguard {
            warnings.push("The kernel has no WireGuard, so the traffic between servers of this cluster is not encrypted".to_owned());
        }
        // Embedded etcd from the start, so more servers can join without a migration.
        let config = format!(
            "cluster-init: true\nsecrets-encryption: true\nwrite-kubeconfig-mode: \"0600\"\nflannel-backend: {}\ncluster-cidr: {pods}\nservice-cidr: {services}\n",
            if wireguard { "wireguard-native" } else { "vxlan" }
        );
        system.write(CONFIG, &config, 0o600)?;
    }
    let config = system.read(CONFIG).unwrap_or_default();
    let network = |name: &str, default: &str| config.lines().find_map(|line| line.strip_prefix(name)).map_or(default, str::trim).to_owned();
    for network in [network("cluster-cidr:", "10.42.0.0/16"), network("service-cidr:", "10.43.0.0/16")] {
        if system.output(&Cmd::new(["firewall-cmd", "--state"])).is_ok_and(|output| output.ok) {
            for arg in [["firewall-cmd", "--permanent"], ["firewall-cmd", "--quiet"]] {
                system.run(&Cmd::new(
                    arg.into_iter().chain(["--zone=trusted"]).map(str::to_owned).chain([format!("--add-source={network}")]),
                ))?;
            }
        }
        if system
            .output(&Cmd::new(["ufw", "status"]))
            .is_ok_and(|output| output.ok && output.stdout.contains("Status: active"))
        {
            system.run(&Cmd::new(["ufw", "allow", "from", &network, "to", "any"]))?;
        }
    }
    Ok(warnings)
}

/// Runs the installer of K3s with the program that is already here. It restarts K3s only after a change.
pub fn install(system: &dyn System) -> Result<()> {
    system.run(
        &Cmd::new(["sh", INSTALLER, "server"])
            .env("INSTALL_K3S_SKIP_DOWNLOAD", "true")
            .env("INSTALL_K3S_SYMLINK", "skip"),
    )?;
    Ok(())
}

pub fn restart(system: &dyn System) -> Result<()> {
    let args: &[&str] = if system.exists("/run/systemd/system") {
        &["systemctl", "restart", "k3s"]
    } else {
        &["rc-service", "k3s", "restart"]
    };
    system.run(&Cmd::new(args.iter().copied()))?;
    Ok(())
}

/// Waits until the cluster can run Coolify.
pub fn wait(cluster: &Cluster) -> Result<()> {
    cluster.wait("The start of K3s", Duration::from_secs(600), || {
        let nodes: Value = serde_json::from_str(&cluster.kubectl(&["get", "nodes", "-o", "json"])?)?;
        let ready = nodes["items"].as_array().is_some_and(|nodes| {
            !nodes.is_empty()
                && nodes.iter().all(|node| {
                    node["status"]["conditions"]
                        .as_array()
                        .is_some_and(|all| all.iter().any(|one| one["type"] == "Ready" && one["status"] == "True"))
                })
        });
        if !ready {
            return Ok(Some("the node is not ready".to_owned()));
        }
        let list: Value = serde_json::from_str(&cluster.kubectl(&["-n", "kube-system", "get", "deployments", "-o", "json"])?)?;
        let items = list["items"].as_array().cloned().unwrap_or_default();
        for name in ["coredns", "local-path-provisioner", "metrics-server", "traefik"] {
            if !items
                .iter()
                .any(|item| item["metadata"]["name"] == name && item["status"]["availableReplicas"].as_u64().unwrap_or(0) > 0)
            {
                return Ok(Some(format!("{name} is not ready")));
            }
        }
        Ok(None)
    })
}

/// Traefik with certificates of Let's Encrypt, kept in a volume. Settings of the admin stay.
pub fn traefik(cluster: &Cluster, email: &str) -> Result<Option<String>> {
    let found = cluster.try_kubectl(&["-n", "kube-system", "get", "helmchartconfig", "traefik", "--ignore-not-found", "-o", "json"])?;
    ensure!(found.ok, "The settings of Traefik cannot be read: {}", crate::system::last_lines(&found.stderr));
    if !found.stdout.trim().is_empty() {
        let config: Value = serde_json::from_str(&found.stdout)?;
        if config["metadata"]["labels"]["app.kubernetes.io/part-of"] != "coolify" {
            return Ok(Some(
                "Traefik has its own HelmChartConfig, so it was not changed. Add a certificate resolver with the name letsencrypt".to_owned(),
            ));
        }
    }
    let mut arguments = vec![
        "--certificatesresolvers.letsencrypt.acme.tlschallenge=true".to_owned(),
        "--certificatesresolvers.letsencrypt.acme.storage=/data/acme.json".to_owned(),
    ];
    if !email.is_empty() {
        arguments.push(format!("--certificatesresolvers.letsencrypt.acme.email={email}"));
    }
    // JSON is YAML too.
    let values = json!({"additionalArguments": arguments, "persistence": {"enabled": true, "size": "128Mi"}});
    cluster.apply(&json!({
        "apiVersion": "helm.cattle.io/v1",
        "kind": "HelmChartConfig",
        "metadata": {"name": "traefik", "namespace": "kube-system", "labels": {"app.kubernetes.io/part-of": "coolify"}},
        "spec": {"valuesContent": values.to_string()},
    }))?;
    Ok(None)
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::system::{Output, fake::Fake};

    pub fn helm_archive() -> Vec<u8> {
        let mut builder = tar::Builder::new(flate2::write::GzEncoder::new(Vec::new(), flate2::Compression::fast()));
        for (name, text) in [("linux-amd64/README.md", "x"), ("linux-amd64/helm", "helm program")] {
            let mut header = tar::Header::new_gnu();
            header.set_size(text.len() as u64);
            header.set_mode(0o755);
            header.set_cksum();
            builder.append_data(&mut header, name, text.as_bytes()).unwrap();
        }
        builder.into_inner().unwrap().finish().unwrap()
    }

    pub fn downloads() -> Downloads {
        let one = |url: &str, bytes: &[u8]| Download {
            url: url.into(),
            sha256: sha256(bytes).leak(),
        };
        Downloads {
            k3s: one("https://x.test/k3s", b"k3s program"),
            helm: one("https://x.test/helm.tar.gz", &helm_archive()),
            installer: one("https://x.test/install.sh", b"installer"),
        }
    }

    /// A good server without anything on it.
    pub fn server() -> Fake {
        let server = Fake::new();
        server.prints("id -u", "0\n");
        server.prints("uname -m", "x86_64\n");
        server.prints("df -Pk", "Filesystem 1024-blocks Used Available Capacity Mounted\n/dev/vda1 100000000 1 99000000 1% /\n");
        server.fails("firewall-cmd --state", "not running");
        server.write("/proc/meminfo", "MemTotal:       8000000 kB\nMemFree: 1 kB\n", 0o644).unwrap();
        server.write("/proc/net/route", "Iface Destination Gateway Flags RefCnt Use Metric Mask MTU Window IRTT\neth0 00000000 0101A8C0 0003 0 0 100 00000000 0 0 0\neth0 0001A8C0 00000000 0001 0 0 100 00FFFFFF 0 0 0\n", 0o644).unwrap();
        fs::create_dir_all(server.path("/run/systemd/system")).unwrap();
        server.answer(|cmd| {
            let target = cmd.args.iter().position(|arg| arg == "-o").filter(|_| cmd.args[0] == "curl")?;
            let body = match cmd.args.last()?.as_str() {
                "https://x.test/k3s" => b"k3s program".to_vec(),
                "https://x.test/helm.tar.gz" => helm_archive(),
                "https://x.test/install.sh" => b"installer".to_vec(),
                _ => return None,
            };
            fs::write(&cmd.args[target + 1], body).unwrap();
            Some(Output { ok: true, ..Output::default() })
        });
        server
    }

    fn refuses(server: &Fake) -> String {
        check(server).unwrap_err().to_string()
    }

    #[test]
    fn a_good_server_passes_without_warnings() {
        assert_eq!(check(&server()).unwrap(), Vec::<String>::new());
    }

    #[test]
    fn a_server_that_cannot_work_is_refused() {
        let server_ = server();
        server_.prints("id -u", "1000\n");
        assert!(refuses(&server_).contains("root"));
        let server_ = server();
        fs::remove_dir(server_.path("/run/systemd/system")).unwrap();
        assert!(refuses(&server_).contains("systemd"));
        let server_ = server();
        server_.write("/proc/meminfo", "MemTotal: 1000000 kB\n", 0o644).unwrap();
        assert!(refuses(&server_).contains("2 GB"));
        let server_ = server();
        server_.prints("df -Pk", "Filesystem 1024-blocks Used Available Capacity Mounted\n/dev/vda1 9 1 5000000 1% /\n");
        assert!(refuses(&server_).contains("10 GB"));
        let server_ = server();
        server_.prints("uname -m", "riscv64\n");
        assert!(arch(&server_).is_err());
    }

    #[test]
    fn a_small_server_gets_warnings() {
        let server = server();
        server.write("/proc/meminfo", "MemTotal: 2000000 kB\n", 0o644).unwrap();
        server.prints("df -Pk", "Filesystem 1024-blocks Used Available Capacity Mounted\n/dev/vda1 9 1 20000000 1% /\n");
        assert_eq!(check(&server).unwrap().len(), 2);
    }

    #[test]
    fn another_cluster_or_coolify_on_docker_is_never_touched() {
        for path in [
            "/etc/rancher/k3s/k3s.yaml",
            "/usr/local/bin/k3s",
            "/etc/rancher/rke2/config.yaml",
            "/etc/kubernetes/kubelet.conf",
            "/var/lib/k0s/x",
            "/data/coolify/source/.env",
        ] {
            let server = server();
            server.write(path, "", 0o600).unwrap();
            assert!(check(&server).is_err(), "{path}");
        }
        let own = server();
        own.write("/usr/local/bin/k3s", "", 0o755).unwrap();
        own.write(STATE, "{}", 0o600).unwrap();
        check(&own).unwrap();
    }

    #[test]
    fn used_ports_are_found_for_both_address_families() {
        let server = server();
        server
            .write(
                "/proc/net/tcp",
                "  sl  local_address rem_address   st\n   0: 00000000:0050 00000000:0000 0A 0\n   1: 0100007F:1F40 00000000:0000 01 0\n",
                0o644,
            )
            .unwrap();
        server
            .write(
                "/proc/net/tcp6",
                "  sl  local_address rem_address   st\n   0: 00000000000000000000000000000000:192B 00000000000000000000000000000000:0000 0A 0\n",
                0o644,
            )
            .unwrap();
        assert!(refuses(&server).contains("80, 6443"), "{}", refuses(&server));
        server.write(STATE, "{}", 0o600).unwrap();
        check(&server).unwrap();
    }

    #[test]
    fn programs_are_installed_only_with_the_right_checksum() {
        let server = server();
        download(&server, &downloads()).unwrap();
        assert_eq!(fs::read(server.path(K3S)).unwrap(), b"k3s program");
        assert_eq!(fs::read(server.path(HELM)).unwrap(), b"helm program");
        assert!(server.lines().iter().filter(|line| line.starts_with("curl")).all(|line| line.contains("--proto =https")));
        let changed = self::server();
        let mut bad = downloads();
        bad.k3s.sha256 = "00";
        assert!(download(&changed, &bad).unwrap_err().to_string().contains("not the expected file"));
        assert!(!changed.exists(K3S) && !changed.exists("/usr/local/lib/coolify/download.part"));
    }

    #[test]
    fn a_second_run_downloads_nothing() {
        let server = server();
        download(&server, &downloads()).unwrap();
        server.prints("helm version", "v4.3.2+gabc\n");
        server.ran.borrow_mut().clear();
        download(&server, &downloads()).unwrap();
        assert!(!server.ran("curl"));
    }

    #[test]
    fn a_newer_k3s_stays() {
        let server = server();
        server.write(K3S, "newer", 0o755).unwrap();
        server.prints("k3s --version", "k3s version v1.99.0+k3s1 (abc)\ngo version go1.26\n");
        download(&server, &downloads()).unwrap();
        assert_eq!(server.read(K3S).unwrap(), "newer");
    }

    #[test]
    fn the_networks_do_not_overlap_with_the_networks_of_the_server() {
        let route = |destination: &str, mask: &str| {
            let server = server();
            server
                .write("/proc/net/route", &format!("head\neth0 {destination} 0 0001 0 0 0 {mask} 0 0 0\n"), 0o644)
                .unwrap();
            free_networks(&server).unwrap()
        };
        let free = |a: &str, b: &str, wide| (a.to_owned(), b.to_owned(), wide);
        assert_eq!(route("0001A8C0", "00FFFFFF"), free("10.42.0.0/16", "10.43.0.0/16", false));
        assert_eq!(route("00052A0A", "00FFFFFF"), free("10.52.0.0/16", "10.53.0.0/16", false));
        assert_eq!(route("00002B0A", "0000FFFF"), free("10.52.0.0/16", "10.53.0.0/16", false));
        assert_eq!(route("0000280A", "0000F8FF"), free("10.52.0.0/16", "10.53.0.0/16", false));
        assert_eq!(route("0000000A", "000000FF"), free("10.42.0.0/16", "10.43.0.0/16", true));
        let full = server();
        let all: String = (0..256).map(|n| format!("eth0 0000{n:02X}0A 0 0001 0 0 0 0000FFFF 0 0 0\n")).collect();
        full.write("/proc/net/route", &format!("head\n{all}"), 0o644).unwrap();
        assert!(free_networks(&full).is_err());
    }

    #[test]
    fn k3s_gets_etcd_encryption_and_private_files() {
        let server = server();
        assert!(prepare(&server).unwrap().is_empty());
        assert_eq!(
            server.read(CONFIG).unwrap(),
            "cluster-init: true\nsecrets-encryption: true\nwrite-kubeconfig-mode: \"0600\"\nflannel-backend: wireguard-native\ncluster-cidr: 10.42.0.0/16\nservice-cidr: 10.43.0.0/16\n"
        );
        let old = self::server();
        old.fails("modprobe", "not found");
        assert!(prepare(&old).unwrap()[0].contains("WireGuard"));
        assert!(old.read(CONFIG).unwrap().contains("flannel-backend: vxlan"));
    }

    #[test]
    fn the_settings_of_the_admin_stay_and_the_firewalls_open_for_pods() {
        let server = server();
        server.write(CONFIG, "cluster-cidr: 10.9.0.0/16\n", 0o600).unwrap();
        server.prints("firewall-cmd --state", "running");
        server.prints("ufw status", "Status: active\n");
        prepare(&server).unwrap();
        assert_eq!(server.read(CONFIG).unwrap(), "cluster-cidr: 10.9.0.0/16\n");
        for line in [
            "firewall-cmd --permanent --zone=trusted --add-source=10.9.0.0/16",
            "firewall-cmd --quiet --zone=trusted --add-source=10.43.0.0/16",
            "ufw allow from 10.9.0.0/16 to any",
        ] {
            assert!(server.ran(line), "{line}: {:#?}", server.lines());
        }
    }

    #[test]
    fn the_wait_ends_when_everything_runs() {
        let server = server();
        server.prints("get nodes", r#"{"items":[{"status":{"conditions":[{"type":"Ready","status":"True"}]}}]}"#);
        let items = |ready: u64| {
            let one = |name: &str| json!({"metadata": {"name": name}, "status": {"availableReplicas": ready}});
            json!({"items": (["coredns", "local-path-provisioner", "metrics-server", "traefik"].map(one))}).to_string()
        };
        server.prints("get deployments", &items(1));
        wait(&Cluster { system: &server }).unwrap();
        server.prints("get deployments", &items(0));
        assert!(wait(&Cluster { system: &server }).unwrap_err().to_string().contains("coredns is not ready"));
        server.prints("get nodes", r#"{"items":[]}"#);
        assert!(wait(&Cluster { system: &server }).unwrap_err().to_string().contains("node is not ready"));
    }

    #[test]
    fn traefik_gets_the_resolver_unless_the_admin_configured_it() {
        let server = server();
        assert!(traefik(&Cluster { system: &server }, "a@x.test").unwrap().is_none());
        let crate::system::Input::Text(text) = server.find("apply").input else { panic!() };
        assert!(text.contains("acme.email=a@x.test") && text.contains("tlschallenge=true"), "{text}");
        let own = self::server();
        own.prints("get helmchartconfig", r#"{"metadata":{"labels":{}}}"#);
        assert!(traefik(&Cluster { system: &own }, "").unwrap().is_some());
        assert!(!own.ran("apply"));
        let ours = self::server();
        ours.prints("get helmchartconfig", r#"{"metadata":{"labels":{"app.kubernetes.io/part-of":"coolify"}}}"#);
        assert!(traefik(&Cluster { system: &ours }, "").unwrap().is_none());
        assert!(ours.ran("apply"));
    }
}
