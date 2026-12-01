//! What this release installs. Every download has a fixed checksum.
include!(concat!(env!("OUT_DIR"), "/chart.rs"));

const fn or(value: Option<&'static str>, default: &'static str) -> &'static str {
    match value {
        Some(value) => value,
        None => default,
    }
}

pub const VERSION: &str = or(option_env!("COOLIFY_VERSION"), "0.0.0");
pub const IMAGE: &str = or(option_env!("COOLIFY_IMAGE"), "docker.io/coollabsio/coolify");
/// Where a release gets its updates. Empty means upstream.
pub const CDN: &str = or(option_env!("COOLIFY_CDN"), "");
pub const CHART_ADDRESS: &str = or(option_env!("COOLIFY_CHART"), "oci://ghcr.io/coollabsio/charts/coolify");
pub const K3S_VERSION: &str = "v1.37.2+k3s1";
pub const HELM_VERSION: &str = "v4.3.2";

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Arch {
    Amd64,
    Arm64,
}

pub struct Download {
    pub url: String,
    pub sha256: &'static str,
}

impl Arch {
    /// From the output of `uname -m`.
    pub fn from_machine(machine: &str) -> Option<Self> {
        match machine {
            "x86_64" | "amd64" => Some(Self::Amd64),
            "aarch64" | "arm64" => Some(Self::Arm64),
            _ => None,
        }
    }

    pub fn k3s(self) -> Download {
        let (name, sha256) = match self {
            Self::Amd64 => ("k3s", "265b3ee6a3198ef14033c63ef46cbb32370d83795199fb6d1b01f21575eddbda"),
            Self::Arm64 => ("k3s-arm64", "a779ccf1e5e2e33a62f5a29c2f1c0bbf99431e100579d4c10f0aa0742a6aa84b"),
        };
        Download {
            url: format!("https://github.com/k3s-io/k3s/releases/download/{}/{name}", escaped_k3s_version()),
            sha256,
        }
    }

    pub fn helm(self) -> Download {
        let (arch, sha256) = match self {
            Self::Amd64 => ("amd64", "d1c0278d46beab79582d7e50f5b3dc206944ba8e577cde618513fd07daa53983"),
            Self::Arm64 => ("arm64", "df31cb61680ef728f82c770e5280dd565617bee6b039d37e85c677288be4bbb0"),
        };
        Download {
            url: format!("https://get.helm.sh/helm-{HELM_VERSION}-linux-{arch}.tar.gz"),
            sha256,
        }
    }
}

pub fn k3s_installer() -> Download {
    Download {
        url: format!("https://raw.githubusercontent.com/k3s-io/k3s/{}/install.sh", escaped_k3s_version()),
        sha256: "ed01f89fd977bf20ac1516bbebf8370bf3ddbaa55dac8aba610956a4c78cc00b",
    }
}

fn escaped_k3s_version() -> String {
    K3S_VERSION.replace('+', "%2B")
}

/// Compares two versions such as 5.1.0 and 5.1.0-rc.1. A pre-release comes before its release.
pub fn compare(a: &str, b: &str) -> std::cmp::Ordering {
    fn key(version: &str) -> (Vec<u64>, bool, Vec<(u8, u64, String)>) {
        let version = version.trim_start_matches('v').split('+').next().unwrap_or_default();
        let (core, pre) = version.split_once('-').unwrap_or((version, ""));
        let parts = pre.split('.').filter(|part| !part.is_empty());
        let pre: Vec<_> = parts.map(|part| part.parse().map_or_else(|_| (1, 0, part.to_owned()), |n| (0, n, String::new()))).collect();
        (core.split('.').map(|n| n.parse().unwrap_or(0)).collect(), pre.is_empty(), pre)
    }
    key(a).cmp(&key(b))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cmp::Ordering::{Equal, Greater, Less};

    #[test]
    fn versions_are_in_the_order_of_their_releases() {
        for (a, b, order) in [
            ("5.0.1", "5.0.10", Less),
            ("5.1.0", "5.1.0-rc.2", Greater),
            ("5.1.0-rc.2", "5.1.0-rc.10", Less),
            ("5.1.0-beta.1", "5.1.0-rc.1", Less),
            ("v1.37.2+k3s1", "1.37.2", Equal),
        ] {
            assert_eq!(compare(a, b), order, "{a} {b}");
        }
    }

    #[test]
    fn every_processor_has_its_own_downloads() {
        let (a, b) = (Arch::from_machine("x86_64").unwrap(), Arch::from_machine("aarch64").unwrap());
        for (one, two) in [(a.k3s(), b.k3s()), (a.helm(), b.helm())] {
            assert_ne!(one.url, two.url);
            assert_ne!(one.sha256, two.sha256);
            assert!(one.url.starts_with("https://") && one.sha256.len() == 64);
        }
        assert_eq!(Arch::from_machine("armv7l"), None);
    }

    #[test]
    fn the_chart_is_complete() {
        let names: Vec<_> = CHART.iter().map(|(name, _)| *name).collect();
        for name in ["Chart.yaml", "values.yaml", "values.schema.json", "templates/web.yaml", "templates/_helpers.tpl"] {
            assert!(names.contains(&name), "{name}");
        }
    }
}
