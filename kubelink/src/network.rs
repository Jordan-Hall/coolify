//! Which addresses a name may lead to. Coolify checked the name once, but its answer can change before each connection.

use std::future::Future;
use std::io;
use std::net::{IpAddr, Ipv4Addr, SocketAddr};
use std::pin::Pin;
use std::task::{Context, Poll};

use hyper_util::client::legacy::connect::dns::{GaiResolver, Name};
use serde::Deserialize;
use tower::Service;

#[derive(Debug, Clone, Copy, Default, PartialEq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Network {
    /// The address has no name, or an administrator named its host.
    #[default]
    Any,
    /// Also private networks, where most clusters are.
    Private,
    Public,
}

/// An IPv4 address can be written as an IPv6 one.
fn plain(ip: IpAddr) -> IpAddr {
    let IpAddr::V6(v6) = ip else { return ip };
    if let Some(v4) = v6.to_ipv4_mapped() {
        return IpAddr::V4(v4);
    }
    match (v6.segments(), v6.octets()) {
        // NAT64, 6to4 and the old compatible form.
        ([0x64, 0xff9b, 0, 0, 0, 0, _, _], [.., a, b, c, d])
        | ([0, 0, 0, 0, 0, 0, _, _], [.., a, b, c, d])
        | ([0x2002, ..], [_, _, a, b, c, d, ..]) => IpAddr::V4(Ipv4Addr::new(a, b, c, d)),
        _ => ip,
    }
}

impl Network {
    fn permits(self, ip: IpAddr) -> bool {
        if self == Self::Any {
            return true;
        }
        let ip = plain(ip);
        let private = match ip {
            IpAddr::V4(v4) => match v4.octets() {
                [0 | 127 | 224..=255, ..] | [169, 254, ..] => return false,
                [10, ..] | [172, 16..=31, ..] | [192, 168, ..] | [100, 64..=127, ..] => true,
                // Reserved for protocols, documentation and tests of networks.
                [192, 0, 0 | 2, _] | [198, 18 | 19, ..] | [198, 51, 100, _] | [203, 0, 113, _] => {
                    return false;
                }
                _ => false,
            },
            IpAddr::V6(v6) => match v6.segments() {
                // The metadata service of a cloud is on a private address.
                [0xfd00, 0xec2, 0, 0, 0, 0, 0, 0x254] => return false,
                [0xfc00..=0xfdff, ..] => true,
                [0x2001, 0xdb8, ..] => return false,
                [0x2000..=0x3fff, ..] => false,
                _ => return false,
            },
        };
        !private || self == Self::Private
    }
}

/// `10.0.0.0/8` or one address. Anything else names nothing.
fn within(entry: &str, ip: IpAddr) -> bool {
    let (base, length) = entry.split_once('/').unwrap_or((entry, ""));
    let Ok(base) = base.parse::<IpAddr>() else {
        return false;
    };
    let (base, ip, bits): (u128, u128, u32) = match (base, plain(ip)) {
        (IpAddr::V4(base), IpAddr::V4(ip)) => (base.to_bits().into(), ip.to_bits().into(), 32),
        (IpAddr::V6(base), IpAddr::V6(ip)) => (base.to_bits(), ip.to_bits(), 128),
        _ => return false,
    };
    let length = match length {
        "" => bits,
        length => match length.parse() {
            Ok(length) if length <= bits => length,
            _ => return false,
        },
    };
    (base ^ ip).checked_shr(bits - length).unwrap_or(0) == 0
}

/// The rule for one cluster.
#[derive(Debug, Clone, Default, PartialEq)]
pub struct Rule {
    pub network: Network,
    /// What the administrator allows beside it.
    pub allow: Vec<String>,
}

impl Rule {
    /// All of the addresses must be allowed: a name with one good and one bad answer is an attempt to get around it.
    fn check(&self, found: Vec<SocketAddr>) -> io::Result<Vec<SocketAddr>> {
        let good = |address: &SocketAddr| {
            let ip = address.ip();
            self.network.permits(ip) || self.allow.iter().any(|entry| within(entry, ip))
        };
        if found.iter().all(good) {
            return Ok(found);
        }
        Err(io::Error::new(
            io::ErrorKind::PermissionDenied,
            "The name leads to an address that is not allowed.",
        ))
    }
}

/// Asks for the addresses of a name and gives them only when the rule allows them, so the check is of what is connected to.
#[derive(Debug, Clone)]
pub struct Resolver {
    rule: Rule,
    inner: GaiResolver,
}

impl Resolver {
    pub fn new(rule: Rule) -> Self {
        let inner = GaiResolver::new();
        Self { rule, inner }
    }
}

impl Service<Name> for Resolver {
    type Response = std::vec::IntoIter<SocketAddr>;
    type Error = io::Error;
    type Future = Pin<Box<dyn Future<Output = io::Result<Self::Response>> + Send>>;

    fn poll_ready(&mut self, context: &mut Context<'_>) -> Poll<io::Result<()>> {
        self.inner.poll_ready(context)
    }

    fn call(&mut self, name: Name) -> Self::Future {
        let (rule, found) = (self.rule.clone(), self.inner.call(name));
        Box::pin(async move { Ok(rule.check(found.await?.collect())?.into_iter()) })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn rule(network: Network, allow: &[&str]) -> Rule {
        let allow = allow.iter().map(|&entry| entry.to_owned()).collect();
        Rule { network, allow }
    }

    fn permits(rule: &Rule, ips: &[&str]) -> bool {
        let address = |ip: &&str| SocketAddr::new(ip.parse().unwrap(), 0);
        rule.check(ips.iter().map(address).collect()).is_ok()
    }

    const PRIVATE: [&str; 8] = [
        "10.0.0.1",
        "172.16.0.1",
        "172.31.255.255",
        "192.168.1.1",
        "100.64.0.1",
        "fd00::1",
        "::ffff:10.0.0.1",
        "64:ff9b::a00:1",
    ];
    const PUBLIC: [&str; 5] = [
        "1.1.1.1",
        "172.32.0.1",
        "100.128.0.1",
        "2606:4700::1111",
        "::ffff:1.1.1.1",
    ];
    const NEVER: [&str; 21] = [
        "127.0.0.1",
        "127.9.9.9",
        "0.0.0.0",
        "169.254.169.254",
        "224.0.0.1",
        "240.0.0.1",
        "255.255.255.255",
        "192.0.2.1",
        "192.0.0.1",
        "198.18.0.1",
        "198.51.100.1",
        "203.0.113.1",
        "::",
        "::1",
        "fe80::1",
        "ff02::1",
        "2001:db8::1",
        "::ffff:127.0.0.1",
        "64:ff9b::7f00:1",
        "2002:7f00:1::",
        "::127.0.0.1",
    ];

    #[test]
    fn gives_only_addresses_of_the_network() {
        let (private, public) = (rule(Network::Private, &[]), rule(Network::Public, &[]));
        for ip in PUBLIC {
            assert!(permits(&public, &[ip]) && permits(&private, &[ip]), "{ip}");
        }
        for ip in PRIVATE {
            assert!(!permits(&public, &[ip]) && permits(&private, &[ip]), "{ip}");
        }
        for ip in NEVER.into_iter().chain(["fd00:ec2::254"]) {
            assert!(!permits(&public, &[ip]), "{ip}");
            assert!(!permits(&private, &[ip]), "{ip}");
            assert!(permits(&Rule::default(), &[ip]), "{ip}");
        }
    }

    #[test]
    fn one_bad_answer_refuses_the_name() {
        assert!(!permits(
            &rule(Network::Public, &[]),
            &["1.1.1.1", "10.0.0.1"]
        ));
    }

    #[test]
    fn also_gives_what_the_administrator_allowed() {
        let rule = rule(
            Network::Public,
            &[
                "10.1.0.0/16",
                "192.168.1.5",
                "fd00::/8",
                "host",
                "10.9.0.0/99",
                "1.2.3.4/x",
            ],
        );
        for ip in ["10.1.2.3", "192.168.1.5", "fd12::1", "::ffff:10.1.0.1"] {
            assert!(permits(&rule, &[ip]), "{ip}");
        }
        for ip in ["10.2.0.1", "192.168.1.6", "10.9.0.1", "127.0.0.1"] {
            assert!(!permits(&rule, &[ip]), "{ip}");
        }
        assert!(within("0.0.0.0/0", "127.0.0.1".parse().unwrap()));
        assert!(within("::/0", "fe80::1".parse().unwrap()));
    }

    #[tokio::test]
    async fn checks_the_answer_that_is_connected_to() {
        let name = || "localhost".parse::<Name>().unwrap();
        let refused = Resolver::new(rule(Network::Private, &[]))
            .call(name())
            .await;
        assert_eq!(refused.unwrap_err().kind(), io::ErrorKind::PermissionDenied);
        assert!(Resolver::new(Rule::default()).call(name()).await.is_ok());
    }
}
