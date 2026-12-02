//! The access to one cluster, as Coolify sends it. It stays in memory only.

use std::time::Duration;

use base64::{Engine, engine::general_purpose::STANDARD};
use hyper_util::client::legacy::{Client as Http, connect::HttpConnector};
use hyper_util::rt::TokioExecutor;
use kube::client::{Body, ClientBuilder, ConfigExt};
use kube::{Client, Config, config::AuthInfo};
use rustls_pki_types::{CertificateDer, pem::PemObject};
use secrecy::{ExposeSecret, SecretString};
use serde::Deserialize;
use subtle::ConstantTimeEq;

use crate::error::Error;
use crate::network::{Network, Resolver, Rule};

/// A list of allowed fields: a kubeconfig can name programs to run and files to read, and neither may reach kubelink.
#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Credential {
    /// `https://host:port`, optionally with a path.
    pub server: String,
    /// The PEM certificates of the authority. Without it, only a public authority is trusted.
    #[serde(default)]
    pub ca: Option<String>,
    /// The name in the certificate, when it is not the host of the server.
    #[serde(default)]
    pub server_name: Option<String>,
    #[serde(default)]
    pub token: Option<SecretString>,
    /// PEM, together with `client_key`.
    #[serde(default)]
    pub client_certificate: Option<String>,
    #[serde(default)]
    pub client_key: Option<SecretString>,
    /// Where the name of the server may lead.
    #[serde(default)]
    pub network: Network,
    /// Addresses and ranges that are allowed beside it.
    #[serde(default)]
    pub allow: Vec<String>,
}

/// A credential never shows its secrets in a log.
impl std::fmt::Debug for Credential {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Credential")
            .field("server", &self.server)
            .finish_non_exhaustive()
    }
}

impl Credential {
    /// True when the other credential gives exactly the same access, so a running connection can stay.
    pub fn same(&self, other: &Self) -> bool {
        let secrets = |c: &Self| {
            [&c.token, &c.client_key].map(|s| {
                s.as_ref()
                    .map_or(String::new(), |s| format!("={}", s.expose_secret()))
            })
        };
        self.server == other.server
            && self.ca == other.ca
            && self.server_name == other.server_name
            && self.network == other.network
            && self.allow == other.allow
            && self.client_certificate == other.client_certificate
            && secrets(self)
                .iter()
                .zip(secrets(other))
                .all(|(a, b)| bool::from(a.as_bytes().ct_eq(b.as_bytes())))
    }

    pub fn config(&self) -> Result<Config, Error> {
        let uri: http::Uri = self
            .server
            .parse()
            .map_err(|_| Error::invalid("The server is not a valid address."))?;
        let authority = uri.authority().map_or("", |a| a.as_str());
        if uri.scheme_str() != Some("https")
            || authority.is_empty()
            || authority.contains('@')
            || uri.query().is_some()
        {
            return Err(Error::invalid(
                "The server must be an https:// address without a user or a query.",
            ));
        }
        if self.client_certificate.is_some() != self.client_key.is_some() {
            return Err(Error::invalid(
                "A client certificate and its key belong together.",
            ));
        }
        let token = self
            .token
            .as_ref()
            .filter(|t| !t.expose_secret().trim().is_empty());
        if token.is_none() && self.client_key.is_none() {
            return Err(Error::invalid(
                "The credential has no token and no client certificate.",
            ));
        }

        let mut config = Config::new(uri);
        config.connect_timeout = Some(Duration::from_secs(10));
        // Writes are decided by Coolify, so a failed request is reported and not sent again here.
        config.default_retry = false;
        config.tls_server_name = self.server_name.clone();
        if let Some(pem) = &self.ca {
            let certificates = CertificateDer::pem_slice_iter(pem.as_bytes())
                .map(|c| c.map(|c| c.as_ref().to_vec()))
                .collect::<Result<Vec<_>, _>>()
                .map_err(|_| Error::invalid("The certificate authority is not valid PEM."))?;
            if certificates.is_empty() {
                return Err(Error::invalid(
                    "The certificate authority has no certificate.",
                ));
            }
            config.root_cert = Some(certificates);
        }
        config.auth_info = AuthInfo {
            token: token.map(|t| SecretString::from(t.expose_secret().trim().to_owned())),
            client_certificate_data: self.client_certificate.as_ref().map(|c| STANDARD.encode(c)),
            client_key_data: self
                .client_key
                .as_ref()
                .map(|k| SecretString::from(STANDARD.encode(k.expose_secret()))),
            ..AuthInfo::default()
        };
        Ok(config)
    }

    pub fn client(&self) -> Result<Client, Error> {
        self.connect(&self.config()?).map_err(|e| {
            Error::invalid(format!(
                "The credential cannot be used: {}",
                Error::from(e).message
            ))
        })
    }

    /// Like the client that kube makes, except for the check of each address.
    fn connect(&self, config: &Config) -> Result<Client, kube::Error> {
        let mut tcp = HttpConnector::new_with_resolver(Resolver::new(Rule {
            network: self.network,
            allow: self.allow.clone(),
        }));
        tcp.enforce_http(false);
        tcp.set_connect_timeout(config.connect_timeout);
        let tls = config.rustls_https_connector_with_connector(tcp)?;
        let http: Http<_, Body> = Http::builder(TokioExecutor::new()).build(tls);
        let service = tower::ServiceBuilder::new()
            .layer(config.base_uri_layer())
            .option_layer(config.auth_layer()?)
            .map_err(tower::BoxError::from)
            .service(http);
        Ok(ClientBuilder::new(service, config.default_namespace.clone()).build())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::{Value, json};

    fn credential(change: Value) -> Result<Credential, serde_json::Error> {
        let mut value = json!({"server": "https://cluster.test:6443", "token": "secret-token"});
        for (key, new) in change.as_object().unwrap() {
            value[key] = new.clone();
        }
        serde_json::from_value(value)
    }

    fn refusal(change: Value) -> String {
        credential(change).unwrap().config().unwrap_err().message
    }

    #[test]
    fn refuses_every_field_that_could_run_a_program_or_read_a_file() {
        for field in [
            "exec",
            "auth-provider",
            "authProvider",
            "tokenFile",
            "client-certificate",
            "certificate-authority",
            "proxy-url",
            "insecure-skip-tls-verify",
            "as",
        ] {
            assert!(credential(json!({field: "x"})).is_err(), "{field}");
        }
    }

    #[test]
    fn refuses_an_address_that_is_not_plain_https() {
        for server in [
            "http://cluster.test",
            "cluster.test:6443",
            "https://user@cluster.test",
            "https://cluster.test/?a=b",
            "file:///etc/passwd",
            "unix:///run/x.sock",
            "",
            "https://",
        ] {
            assert!(
                refusal(json!({"server": server})).contains("address"),
                "{server}"
            );
        }
    }

    #[test]
    fn accepts_an_address_with_a_path_and_an_ipv6_host() {
        for server in [
            "https://rancher.test/k8s/clusters/c-1",
            "https://[fd00::1]:6443",
        ] {
            assert!(
                credential(json!({"server": server}))
                    .unwrap()
                    .config()
                    .is_ok(),
                "{server}"
            );
        }
    }

    #[test]
    fn refuses_a_credential_without_access() {
        for token in [Value::Null, json!(""), json!(" \n")] {
            assert!(refusal(json!({"token": token})).contains("no token"));
        }
    }

    #[test]
    fn refuses_half_a_client_certificate() {
        assert!(refusal(json!({"client_certificate": "x"})).contains("belong together"));
        assert!(refusal(json!({"client_key": "x"})).contains("belong together"));
    }

    #[test]
    fn refuses_an_authority_without_a_certificate() {
        assert!(refusal(json!({"ca": "nonsense"})).contains("no certificate"));
        assert!(
            refusal(json!({"ca": "-----BEGIN CERTIFICATE-----\n!!\n-----END CERTIFICATE-----\n"}))
                .contains("not valid PEM")
        );
    }

    #[test]
    fn always_checks_the_certificate_of_the_server() {
        let config = credential(json!({"server_name": "kubernetes.default"}))
            .unwrap()
            .config()
            .unwrap();
        assert!(!config.accept_invalid_certs);
        assert_eq!(
            config.tls_server_name.as_deref(),
            Some("kubernetes.default")
        );
        assert!(config.proxy_url.is_none());
    }

    #[tokio::test]
    async fn connects_only_where_the_name_may_lead() {
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();
        tokio::spawn(async move { while listener.accept().await.is_ok() {} });
        let error = async |network: &str| {
            let server = format!("https://localhost:{port}");
            let change = json!({"server": server, "network": network});
            let client = credential(change).unwrap().client().unwrap();
            format!("{:?}", client.apiserver_version().await.unwrap_err())
        };
        let _ = rustls::crypto::ring::default_provider().install_default();
        assert!(error("private").await.contains("not allowed"));
        assert!(!error("any").await.contains("not allowed"));
        assert!(credential(json!({"network": "other"})).is_err());
    }

    #[test]
    fn does_not_show_secrets() {
        let shown = format!(
            "{:?}",
            credential(json!({"client_key": "secret-key"})).unwrap()
        );
        assert!(!shown.contains("secret"), "{shown}");
    }

    #[test]
    fn knows_when_the_access_changed() {
        let first = credential(json!({})).unwrap();
        assert!(first.same(&credential(json!({})).unwrap()));
        for change in [
            json!({"token": "other"}),
            json!({"server": "https://other.test"}),
            json!({"ca": "x"}),
            json!({"client_key": ""}),
            json!({"client_certificate": "x"}),
            json!({"server_name": "x"}),
            json!({"network": "public"}),
            json!({"allow": ["10.0.0.0/8"]}),
            json!({"token": null}),
        ] {
            assert!(
                !first.same(&credential(change.clone()).unwrap()),
                "{change}"
            );
        }
    }
}
