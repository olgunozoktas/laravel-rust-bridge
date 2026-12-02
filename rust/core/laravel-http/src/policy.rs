//! Outbound HTTP security policy: scheme validation, header injection prevention, SSRF
//! protection against private/link-local/metadata IP ranges, host allowlisting, and response
//! size capping.

use std::collections::BTreeMap;
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};

use url::Url;

/// Default maximum response body accepted per request (8 MiB).
pub const DEFAULT_MAX_RESPONSE_BODY_BYTES: usize = 8 * 1024 * 1024;

/// Default maximum requests accepted in a single batch.
pub const DEFAULT_MAX_BATCH_SIZE: usize = 1024;

/// Security policy applied to every outgoing request dispatched by [`crate::LaravelHttpBridge`].
#[derive(Debug, Clone)]
pub struct OutboundHttpPolicy {
    /// Rejects loopback, RFC1918, link-local (including cloud metadata 169.254.169.254), ULA,
    /// and IPv4-mapped private IPv6 destinations after DNS resolution.
    pub block_private_networks: bool,
    /// Optional host allowlist (`example.com` for exact match, `*.example.com` for subdomains).
    pub allowed_hosts: Vec<String>,
    /// Maximum number of requests accepted in one `send_batch` call.
    pub max_batch_size: usize,
    /// Maximum response body size kept per request before rejecting with `response_too_large`.
    pub max_response_body_bytes: usize,
}

impl Default for OutboundHttpPolicy {
    fn default() -> Self {
        Self {
            block_private_networks: false,
            allowed_hosts: Vec::new(),
            max_batch_size: DEFAULT_MAX_BATCH_SIZE,
            max_response_body_bytes: DEFAULT_MAX_RESPONSE_BODY_BYTES,
        }
    }
}

impl OutboundHttpPolicy {
    /// Strict production preset blocking loopback, private, and link-local/metadata networks.
    #[must_use]
    pub fn strict_production() -> Self {
        Self {
            block_private_networks: true,
            ..Self::default()
        }
    }

    /// Validates headers for CR/LF/NUL injection before sending.
    pub(crate) fn validate_headers(headers: &BTreeMap<String, String>) -> Result<(), String> {
        for (name, value) in headers {
            if name.trim().is_empty()
                || name.bytes().any(|b| matches!(b, b'\r' | b'\n' | 0))
                || value.bytes().any(|b| matches!(b, b'\r' | b'\n' | 0))
            {
                return Err(format!(
                    "header `{name}` contains invalid control characters"
                ));
            }
        }
        Ok(())
    }

    /// Validates URL scheme, optional host allowlist, and (when enabled) resolves DNS to ensure
    /// no resolved IP targets a private, loopback, or cloud-metadata address.
    pub(crate) async fn validate_url(&self, raw_url: &str) -> Result<Url, String> {
        let parsed = Url::parse(raw_url).map_err(|error| format!("invalid URL: {error}"))?;

        match parsed.scheme() {
            "http" | "https" => {}
            scheme => {
                return Err(format!(
                    "scheme `{scheme}` is not permitted (only http and https are allowed)"
                ));
            }
        }

        let host = parsed
            .host_str()
            .ok_or_else(|| "URL must contain a host".to_owned())?;

        if !self.allowed_hosts.is_empty() && !host_matches_allowlist(host, &self.allowed_hosts) {
            return Err(format!("host `{host}` is not in the outbound allowlist"));
        }

        if self.block_private_networks {
            // Check literal IP hosts immediately without DNS.
            let stripped = host.trim_start_matches('[').trim_end_matches(']');
            if let Ok(ip) = stripped.parse::<IpAddr>() {
                if is_blocked_ip(ip) {
                    return Err(format!(
                        "destination IP `{ip}` is blocked by private-network SSRF policy"
                    ));
                }
                return Ok(parsed);
            }

            let port = parsed.port_or_known_default().unwrap_or(80);
            let addrs = tokio::net::lookup_host((host, port))
                .await
                .map_err(|error| format!("DNS resolution failed for `{host}`: {error}"))?;

            let mut resolved_any = false;
            for addr in addrs {
                resolved_any = true;
                if is_blocked_ip(addr.ip()) {
                    return Err(format!(
                        "host `{host}` resolved to blocked IP `{}` under SSRF policy",
                        addr.ip()
                    ));
                }
            }

            if !resolved_any {
                return Err(format!("host `{host}` resolved to no IP addresses"));
            }
        }

        Ok(parsed)
    }
}

fn host_matches_allowlist(host: &str, patterns: &[String]) -> bool {
    let lower_host = host.to_ascii_lowercase();
    patterns.iter().any(|pattern| {
        let p = pattern.trim().to_ascii_lowercase();
        if let Some(suffix) = p.strip_prefix("*.") {
            lower_host.ends_with(&format!(".{suffix}"))
        } else {
            lower_host == p
        }
    })
}

/// Returns `true` for loopback, private, link-local (AWS/GCP/Azure metadata), CGNAT, multicast,
/// unspecified, or IPv4-mapped private IPv6 addresses.
#[must_use]
pub fn is_blocked_ip(ip: IpAddr) -> bool {
    match ip {
        IpAddr::V4(v4) => is_blocked_v4(v4),
        IpAddr::V6(v6) => is_blocked_v6(v6),
    }
}

fn is_blocked_v4(ip: Ipv4Addr) -> bool {
    let [a, b, _, _] = ip.octets();
    ip.is_private()
        || ip.is_loopback()
        || ip.is_link_local()
        || ip.is_broadcast()
        || ip.is_unspecified()
        || ip.is_multicast()
        || ip.is_documentation()
        || a == 0
        // Shared Address Space / CGNAT (100.64.0.0/10)
        || (a == 100 && (64..=127).contains(&b))
        // Benchmarking (198.18.0.0/15)
        || (a == 198 && (b == 18 || b == 19))
}

fn is_blocked_v6(ip: Ipv6Addr) -> bool {
    if let Some(v4) = ip.to_ipv4_mapped() {
        return is_blocked_v4(v4);
    }

    let segments = ip.segments();
    ip.is_loopback()
        || ip.is_unspecified()
        || ip.is_multicast()
        // Unique Local Addresses (fc00::/7)
        || (segments[0] & 0xfe00) == 0xfc00
        // Link-local unicast (fe80::/10)
        || (segments[0] & 0xffc0) == 0xfe80
}
