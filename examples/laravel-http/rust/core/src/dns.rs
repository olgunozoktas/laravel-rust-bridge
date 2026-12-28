//! Anti-DNS-rebinding resolver integrated directly into `laravel-rust-client`'s `reqwest` transport.
//!
//! Checking DNS inside a separate preflight step leaves a Time-Of-Check-to-Time-Of-Use (TOCTOU)
//! window where a TTL=0 DNS server returns a public IP during validation and a private/metadata IP
//! when the HTTP client connects. Installing [`SafeDnsResolver`] directly on `reqwest::ClientBuilder`
//! validates every resolved IP once and passes those exact verified `SocketAddr` entries to the
//! TCP connector, eliminating both the second DNS lookup and DNS rebinding attacks.

use std::fmt;
use std::net::SocketAddr;

use laravel::http::client::reqwest::dns::{Addrs, Name, Resolve, Resolving};

use crate::policy::is_blocked_ip;

/// Marker prefix embedded in DNS policy rejection errors so `execute_single` can classify them
/// reliably as `policy_blocked`.
pub(crate) const SSRF_DNS_BLOCK_MARKER: &str = "SSRF_DNS_BLOCKED:";

/// Structured error returned by [`SafeDnsResolver`] when DNS resolves to a private, loopback,
/// link-local, or cloud-metadata IP address.
#[derive(Debug)]
pub struct SsrfBlockedDnsError {
    host: String,
    reason: String,
}

impl fmt::Display for SsrfBlockedDnsError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(
            f,
            "{SSRF_DNS_BLOCK_MARKER} host `{}` {}",
            self.host, self.reason
        )
    }
}

impl std::error::Error for SsrfBlockedDnsError {}

/// Custom `reqwest` DNS resolver that rejects any host resolving to a blocked IP address.
#[derive(Debug, Default, Clone, Copy)]
pub struct SafeDnsResolver;

impl Resolve for SafeDnsResolver {
    fn resolve(&self, name: Name) -> Resolving {
        let host = name.as_str().to_owned();
        Box::pin(async move {
            let resolved = tokio::net::lookup_host((host.as_str(), 0)).await?;
            let mut safe_addrs: Vec<SocketAddr> = Vec::new();

            for addr in resolved {
                if is_blocked_ip(addr.ip()) {
                    let err: Box<dyn std::error::Error + Send + Sync> =
                        Box::new(SsrfBlockedDnsError {
                            host: host.clone(),
                            reason: format!(
                                "resolved to blocked IP `{}` under SSRF policy",
                                addr.ip()
                            ),
                        });
                    return Err(err);
                }
                safe_addrs.push(addr);
            }

            if safe_addrs.is_empty() {
                let err: Box<dyn std::error::Error + Send + Sync> = Box::new(SsrfBlockedDnsError {
                    host,
                    reason: "resolved to no IP addresses".to_owned(),
                });
                return Err(err);
            }

            let iter: Addrs = Box::new(safe_addrs.into_iter());
            Ok(iter)
        })
    }
}

/// Checks an error and its entire `source()` chain for a typed [`SsrfBlockedDnsError`].
///
/// Relies solely on typed downcasting (`err.is::<SsrfBlockedDnsError>()`) so attacker-controlled
/// URLs containing the literal string `SSRF_DNS_BLOCKED:` cannot spoof `policy_blocked`.
pub(crate) fn is_ssrf_dns_error(error: &(dyn std::error::Error + 'static)) -> bool {
    let mut current: Option<&(dyn std::error::Error + 'static)> = Some(error);
    while let Some(err) = current {
        if err.is::<SsrfBlockedDnsError>() {
            return true;
        }
        current = err.source();
    }
    false
}

#[cfg(test)]
mod tests {
    use std::str::FromStr;

    use super::*;

    #[tokio::test]
    async fn blocks_localhost_dns_resolution() {
        let resolver = SafeDnsResolver;
        let name = Name::from_str("localhost").expect("valid host name");
        let err = resolver
            .resolve(name)
            .await
            .err()
            .expect("localhost must be blocked by SafeDnsResolver");
        assert!(err.to_string().contains(SSRF_DNS_BLOCK_MARKER));
        assert!(is_ssrf_dns_error(err.as_ref()));
    }

    #[test]
    fn v070_url_spoofed_marker_string_is_not_classified_as_ssrf_dns_error() {
        let spoofed = std::io::Error::other(format!(
            "error sending request for url (https://example.com/{SSRF_DNS_BLOCK_MARKER}): connection refused"
        ));
        assert!(
            !is_ssrf_dns_error(&spoofed),
            "non-SsrfBlockedDnsError containing marker text must never be treated as SSRF DNS block"
        );
    }
}
