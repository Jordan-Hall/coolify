//! What to install. Order: flag, environment, saved settings of this server, default.
use crate::{release, system::System};
use anyhow::{Context, Result, bail, ensure};
use clap::Args;
use serde_json::{Map, Value, json};

pub const STATE: &str = "/etc/coolify/install.json";

#[derive(Args, Debug, Default, Clone)]
pub struct InstallArgs {
    /// The Coolify version. This program installs its own version only.
    pub version: Option<String>,
    /// Where Coolify runs: k3s
    #[arg(long)]
    pub runtime: Option<String>,
    /// Address of the dashboard, for example coolify.example.com. A start of http:// turns TLS off.
    #[arg(long)]
    pub domain: Option<String>,
    /// Email address for the TLS certificates of Let's Encrypt
    #[arg(long)]
    pub acme_email: Option<String>,
    /// File with PEM certificates to trust besides the public ones
    #[arg(long)]
    pub extra_ca: Option<String>,
    /// Recovery kit of an earlier installation, to continue with its keys
    #[arg(long)]
    pub recovery_kit: Option<String>,
    /// Show the settings and changes, and change nothing
    #[arg(long)]
    pub plan: bool,
    /// Use the preview versions
    #[arg(long, conflicts_with = "nightly")]
    pub preview: bool,
    /// Use the nightly versions
    #[arg(long)]
    pub nightly: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Source {
    Flag,
    Environment,
    Saved,
    Default,
}

impl Source {
    pub fn name(self) -> &'static str {
        match self {
            Self::Flag => "flag",
            Self::Environment => "environment",
            Self::Saved => "saved",
            Self::Default => "default",
        }
    }
}

#[derive(Debug, Clone)]
pub struct Setting {
    pub value: String,
    pub source: Source,
}

/// Every setting with its name in the saved file and in the environment.
const SETTINGS: &[(&str, &str, &str)] = &[
    ("runtime", "COOLIFY_RUNTIME", "k3s"),
    ("domain", "COOLIFY_DOMAIN", ""),
    ("acme_email", "COOLIFY_ACME_EMAIL", ""),
    ("extra_ca", "COOLIFY_EXTRA_CA", ""),
    ("cdn", "COOLIFY_CDN", release::CDN),
    ("image", "COOLIFY_IMAGE", ""),
    ("registry", "REGISTRY_URL", ""),
    ("channel", "COOLIFY_CHANNEL", "stable"),
    ("autoupdate", "AUTOUPDATE", ""),
];

#[derive(Debug, Clone)]
pub struct Options {
    settings: Vec<(&'static str, Setting)>,
    pub recovery_kit: Option<String>,
    pub root_user: Option<RootUser>,
}

#[derive(Clone, PartialEq, Eq)]
pub struct RootUser {
    pub name: String,
    pub email: String,
    pub password: String,
}

impl std::fmt::Debug for RootUser {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter.write_str("RootUser")
    }
}

/// The installation that this server has, if any.
pub fn saved(system: &dyn System) -> Result<Option<Map<String, Value>>> {
    let Some(text) = system.read(STATE) else { return Ok(None) };
    let state: Map<String, Value> = serde_json::from_str(&text).with_context(|| format!("{STATE} is damaged. Restore it from a backup"))?;
    Ok(Some(state))
}

impl Options {
    pub fn resolve(args: &InstallArgs, system: &dyn System) -> Result<Self> {
        let saved = saved(system)?.unwrap_or_default();
        let flag = |name: &str| match name {
            "runtime" => args.runtime.clone(),
            "domain" => args.domain.clone(),
            "acme_email" => args.acme_email.clone(),
            "extra_ca" => args.extra_ca.clone(),
            "channel" if args.preview => Some("preview".to_owned()),
            "channel" if args.nightly => Some("nightly".to_owned()),
            _ => None,
        };
        let settings = SETTINGS
            .iter()
            .map(|(name, variable, default)| {
                let saved = saved.get(*name).and_then(Value::as_str).filter(|value| !value.is_empty());
                let (value, source) = if let Some(value) = flag(name) {
                    (value, Source::Flag)
                } else if let Some(value) = system.var(variable) {
                    (value, Source::Environment)
                } else if let Some(value) = saved {
                    (value.to_owned(), Source::Saved)
                } else {
                    ((*default).to_owned(), Source::Default)
                };
                (*name, Setting { value, source })
            })
            .collect();
        let root_user = match (system.var("ROOT_USER_EMAIL"), system.var("ROOT_USER_PASSWORD")) {
            (Some(email), Some(password)) => Some(RootUser {
                name: system.var("ROOT_USERNAME").unwrap_or_else(|| "Root User".to_owned()),
                email,
                password,
            }),
            (None, None) => None,
            _ => bail!("Set both ROOT_USER_EMAIL and ROOT_USER_PASSWORD, or neither of them"),
        };
        let options = Self {
            settings,
            recovery_kit: args.recovery_kit.clone(),
            root_user,
        };
        options.validate()?;
        if let Some(version) = &args.version {
            let version = version.trim_start_matches(['v', 'V']);
            ensure!(
                version == release::VERSION,
                "This installer installs Coolify {}, not {version}. Get the installer of that version",
                release::VERSION
            );
        }
        if let Some(old) = saved.get("version").and_then(Value::as_str) {
            ensure!(
                release::compare(old, release::VERSION).is_le(),
                "Coolify {old} is installed and cannot go back to {}. Restore a backup of that version instead",
                release::VERSION
            );
        }
        if let Some(old) = saved.get("runtime").and_then(Value::as_str) {
            ensure!(
                old == options.get("runtime"),
                "Coolify runs on {old} on this server. A change of the runtime is a migration, not an installation"
            );
        }
        Ok(options)
    }

    pub fn get(&self, name: &str) -> &str {
        self.settings.iter().find(|(key, _)| *key == name).map_or("", |(_, setting)| setting.value.as_str())
    }

    pub fn settings(&self) -> &[(&'static str, Setting)] {
        &self.settings
    }

    fn validate(&self) -> Result<()> {
        let runtime = self.get("runtime");
        ensure!(runtime == "k3s", "Unknown runtime \"{runtime}\". Use docker or k3s");
        let domain = self.host();
        ensure!(
            domain.is_empty() || is_host(domain),
            "\"{}\" is not a host name such as coolify.example.com",
            self.get("domain")
        );
        let email = self.get("acme_email");
        ensure!(
            email.is_empty() || (email.split_once('@').is_some_and(|(a, b)| !a.is_empty() && is_host(b)) && email.chars().all(|c| c.is_ascii_graphic() && !"\"'\\,".contains(c))),
            "\"{email}\" is not an email address"
        );
        let cdn = self.get("cdn");
        ensure!(
            cdn.is_empty() || (cdn.starts_with("https://") && cdn.chars().all(|c| c.is_ascii_alphanumeric() || "._~:/-".contains(c))),
            "COOLIFY_CDN must be an https:// URL using only letters, digits and . _ ~ : / -"
        );
        for (name, variable) in [("image", "COOLIFY_IMAGE"), ("registry", "REGISTRY_URL")] {
            let value = self.get(name);
            ensure!(
                value.chars().all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || "._:/-".contains(c)),
                "{variable} may only use lowercase letters, digits and . _ : / -"
            );
        }
        ensure!(
            ["stable", "preview", "nightly"].contains(&self.get("channel")),
            "Unknown channel \"{}\"",
            self.get("channel")
        );
        Ok(())
    }

    /// The host name without http:// or https://.
    pub fn host(&self) -> &str {
        let domain = self.get("domain");
        let domain = domain.strip_prefix("https://").or_else(|| domain.strip_prefix("http://")).unwrap_or(domain);
        domain.trim_end_matches('/')
    }

    pub fn tls(&self) -> bool {
        !self.host().is_empty() && !self.get("domain").starts_with("http://")
    }

    fn registry(&self) -> Option<&str> {
        Some(self.get("registry").trim_end_matches('/')).filter(|registry| !registry.is_empty() && *registry != "docker.io")
    }

    pub fn image(&self) -> String {
        match (self.get("image"), self.registry()) {
            ("", Some(registry)) => format!("{registry}/coollabsio/coolify"),
            ("", None) => release::IMAGE.to_owned(),
            (image, _) => image.to_owned(),
        }
    }

    /// The values of the chart. A setting that nobody chose is absent, so a later change of it by an admin stays.
    pub fn values(&self, root_secret: bool, extra_ca: bool) -> Value {
        let mut values = json!({
            "owner": "coolifyctl",
            "chart": release::CHART_ADDRESS,
            "image": {"repository": self.image(), "tag": release::VERSION, "digest": ""},
        });
        let mut env = Map::new();
        let cdn = self.get("cdn").trim_end_matches('/');
        if !cdn.is_empty() {
            env.insert("COOLIFY_CDN".into(), cdn.into());
            env.insert("VERSIONS_URL".into(), format!("{cdn}/versions.json").into());
            env.insert("RELEASES_URL".into(), format!("{cdn}/releases.json").into());
        }
        if self.get("autoupdate").eq_ignore_ascii_case("false") {
            env.insert("AUTOUPDATE".into(), "false".into());
        }
        if !env.is_empty() {
            values["env"] = Value::Object(env);
        }
        if root_secret {
            values["rootUser"] = json!({"existingSecret": crate::install::ROOT_SECRET});
        }
        if extra_ca {
            values["extraCa"] = json!({"configMap": crate::install::CA_CONFIG, "key": "ca.crt"});
        }
        if !self.host().is_empty() {
            values["domain"] = self.host().into();
            values["ingress"] = json!({"enabled": true, "className": "traefik", "tls": {"enabled": self.tls()}, "annotations": {}});
            if self.tls() {
                values["ingress"]["annotations"] = json!({
                    "traefik.ingress.kubernetes.io/router.entrypoints": "websecure",
                    "traefik.ingress.kubernetes.io/router.tls.certresolver": "letsencrypt",
                });
            }
        }
        if let Some(registry) = self.registry() {
            values["postgresql"] = json!({"image": format!("{registry}/library/postgres:15-alpine")});
            values["redis"] = json!({"image": format!("{registry}/library/redis:7-alpine")});
        }
        values
    }

    /// The saved file. It never has a password, a key or a token.
    pub fn state(&self, done: bool) -> String {
        let mut state = Map::new();
        state.insert("version".into(), release::VERSION.into());
        state.insert("k3s".into(), release::K3S_VERSION.into());
        for (name, setting) in &self.settings {
            if setting.source != Source::Default || *name == "runtime" {
                state.insert((*name).into(), setting.value.clone().into());
            }
        }
        state.insert("complete".into(), done.into());
        format!("{:#}\n", Value::Object(state))
    }
}

fn is_host(text: &str) -> bool {
    text.len() <= 253
        && text.contains('.')
        && text
            .split('.')
            .all(|label| !label.is_empty() && label.len() <= 63 && !label.starts_with('-') && !label.ends_with('-') && label.chars().all(|c| c.is_ascii_alphanumeric() || c == '-'))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::system::fake::Fake;

    fn resolve(args: InstallArgs, server: &Fake) -> Result<Options> {
        Options::resolve(&args, server)
    }

    #[test]
    fn a_flag_wins_over_the_environment_over_the_saved_file_over_the_default() {
        let mut server = Fake::new();
        let source = |server: &Fake, args| {
            let options = resolve(args, server).unwrap();
            let (_, setting) = options.settings().iter().find(|(name, _)| *name == "domain").unwrap().clone();
            (setting.value, setting.source)
        };
        assert_eq!(source(&server, InstallArgs::default()), (String::new(), Source::Default));
        server.write(STATE, r#"{"runtime":"k3s","domain":"saved.test"}"#, 0o600).unwrap();
        assert_eq!(source(&server, InstallArgs::default()), ("saved.test".into(), Source::Saved));
        server.vars.insert("COOLIFY_DOMAIN".into(), "env.test".into());
        assert_eq!(source(&server, InstallArgs::default()), ("env.test".into(), Source::Environment));
        assert_eq!(
            source(
                &server,
                InstallArgs {
                    domain: Some("flag.test".into()),
                    ..Default::default()
                }
            ),
            ("flag.test".into(), Source::Flag)
        );
    }

    #[test]
    fn bad_settings_are_refused_before_any_command_runs() {
        for (name, value) in [
            ("COOLIFY_RUNTIME", "podman"),
            ("COOLIFY_DOMAIN", "a b.test"),
            ("COOLIFY_DOMAIN", "localhost"),
            ("COOLIFY_DOMAIN", "-x.test"),
            ("COOLIFY_DOMAIN", "x.test/path"),
            ("COOLIFY_ACME_EMAIL", "nobody"),
            ("COOLIFY_ACME_EMAIL", "a\"b@x.test"),
            ("COOLIFY_CDN", "http://x.test"),
            ("COOLIFY_CDN", "https://x.test/$(id)"),
            ("COOLIFY_IMAGE", "Image Name"),
            ("REGISTRY_URL", "reg,x"),
            ("COOLIFY_CHANNEL", "beta"),
            ("ROOT_USER_EMAIL", "only@email.test"),
        ] {
            let mut server = Fake::new();
            server.vars.insert(name.into(), value.into());
            assert!(resolve(InstallArgs::default(), &server).is_err(), "{name}={value}");
            assert!(server.lines().is_empty());
        }
    }

    #[test]
    fn a_domain_gets_tls_unless_it_starts_with_http() {
        for (domain, host, tls) in [
            ("c.test", "c.test", true),
            ("https://c.test/", "c.test", true),
            ("http://c.test", "c.test", false),
            ("", "", false),
        ] {
            let mut server = Fake::new();
            server.vars.insert("COOLIFY_DOMAIN".into(), domain.into());
            let options = resolve(InstallArgs::default(), &server).unwrap();
            assert_eq!((options.host(), options.tls()), (host, tls), "{domain}");
        }
    }

    #[test]
    fn a_rerun_never_goes_back_or_changes_the_runtime() {
        let server = Fake::new();
        server.write(STATE, r#"{"version":"99.0.0","runtime":"k3s"}"#, 0o600).unwrap();
        assert!(resolve(InstallArgs::default(), &server).unwrap_err().to_string().contains("cannot go back"));
        server.write(STATE, r#"{"version":"0.0.0","runtime":"kubeadm"}"#, 0o600).unwrap();
        assert!(
            resolve(
                InstallArgs {
                    runtime: Some("k3s".into()),
                    ..Default::default()
                },
                &server
            )
            .unwrap_err()
            .to_string()
            .contains("migration")
        );
        server.write(STATE, "{", 0o600).unwrap();
        assert!(resolve(InstallArgs::default(), &server).unwrap_err().to_string().contains("damaged"));
    }

    #[test]
    fn another_version_is_refused() {
        let version = |version: &str| {
            resolve(
                InstallArgs {
                    version: Some(version.into()),
                    ..Default::default()
                },
                &Fake::new(),
            )
        };
        assert!(version("9.9.9").is_err());
        assert!(version(&format!("v{}", release::VERSION)).is_ok());
    }

    #[test]
    fn the_saved_file_has_no_secret_and_gives_the_same_settings_again() {
        let mut server = Fake::new();
        for (name, value) in [
            ("ROOT_USER_EMAIL", "a@x.test"),
            ("ROOT_USER_PASSWORD", "hunter2"),
            ("COOLIFY_DOMAIN", "c.test"),
            ("COOLIFY_CDN", "https://cdn.test/x"),
        ] {
            server.vars.insert(name.into(), value.into());
        }
        let options = resolve(InstallArgs::default(), &server).unwrap();
        let state = options.state(true);
        assert!(!state.contains("hunter2") && !state.contains("a@x.test"), "{state}");
        assert!(!format!("{options:?}").contains("hunter2"));
        let again = Fake::new();
        again.write(STATE, &state, 0o600).unwrap();
        let again = resolve(InstallArgs::default(), &again).unwrap();
        assert_eq!(again.values(false, false), options.values(false, false));
    }

    #[test]
    fn the_values_have_only_what_was_chosen() {
        let options = resolve(InstallArgs::default(), &Fake::new()).unwrap();
        let values = options.values(false, false);
        assert_eq!(values.as_object().unwrap().keys().collect::<Vec<_>>(), ["owner", "chart", "image"]);
        assert_eq!(values["owner"], "coolifyctl");

        let mut server = Fake::new();
        for (name, value) in [
            ("COOLIFY_DOMAIN", "c.test"),
            ("REGISTRY_URL", "reg.test:5000"),
            ("AUTOUPDATE", "false"),
            ("COOLIFY_CDN", "https://cdn.test/x/"),
        ] {
            server.vars.insert(name.into(), value.into());
        }
        let values = resolve(InstallArgs::default(), &server).unwrap().values(true, true);
        assert_eq!(values["image"]["repository"], "reg.test:5000/coollabsio/coolify");
        assert_eq!(values["postgresql"]["image"], "reg.test:5000/library/postgres:15-alpine");
        assert_eq!(
            values["env"],
            json!({"COOLIFY_CDN": "https://cdn.test/x", "VERSIONS_URL": "https://cdn.test/x/versions.json", "RELEASES_URL": "https://cdn.test/x/releases.json", "AUTOUPDATE": "false"})
        );
        assert_eq!(values["ingress"]["tls"]["enabled"], true);
        assert_eq!(values["rootUser"]["existingSecret"], crate::install::ROOT_SECRET);
        server.vars.insert("COOLIFY_IMAGE".into(), "ghcr.io/me/coolify".into());
        assert_eq!(resolve(InstallArgs::default(), &server).unwrap().image(), "ghcr.io/me/coolify");
    }
}
