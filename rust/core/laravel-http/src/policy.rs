//! Outbound HTTP security policy: scheme validation, header injection prevention, SSRF
//! protection against private/link-local/metadata IP ranges, host allowlisting, and response
//! size capping.

use std::collections::BTreeMap;
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};

use url::Url;

/// Default maximum response body accepted per request (8 MiB).
pub const DEFAULT_MAX_RESPONSE_BODY_BYTES: usize = 8 * 1024 * 1024;

/// Default maximum request body accepted per request (4 MiB).
pub const DEFAULT_MAX_REQUEST_BODY_BYTES: usize = 4 * 1024 * 1024;

/// Default maximum requests accepted in a single batch.
pub const DEFAULT_MAX_BATCH_SIZE: usize = 1024;

/// Security policy applied to every outgoing request dispatched by [`crate::LaravelHttpBridge`].
#[derive(Debug, Clone)]
pub struct OutboundHttpPolicy {
    /// Rejects loopback, RFC1918, link-local (including cloud metadata 169.254.169.254), ULA,
    /// and IPv4-mapped private IPv6 destinations atomically inside the transport DNS resolver.
    pub block_private_networks: bool,
    /// Optional host allowlist (`example.com` for exact match, `*.example.com` for subdomains).
    pub allowed_hosts: Vec<String>,
    /// Maximum number of requests accepted in one `send_batch` call.
    pub max_batch_size: usize,
    /// Maximum request body size permitted per request before rejecting with `request_too_large`.
    pub max_request_body_bytes: usize,
    /// Maximum response body size kept per request before rejecting with `response_too_large`.
    pub max_response_body_bytes: usize,
}

impl Default for OutboundHttpPolicy {
    fn default() -> Self {
        Self {
            block_private_networks: false,
            allowed_hosts: Vec::new(),
            max_batch_size: DEFAULT_MAX_BATCH_SIZE,
            max_request_body_bytes: DEFAULT_MAX_REQUEST_BODY_BYTES,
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

    /// Validates URL scheme, optional host allowlist, and literal IP restrictions synchronously.
    ///
    /// Hostname DNS validation runs atomically inside [`crate::dns::SafeDnsResolver`] attached to
    /// `reqwest`'s connector so DNS is resolved only once and DNS-rebinding TOCTOU is eliminated.
    pub(crate) fn validate_url_preflight(&self, raw_url: &str) -> Result<Url, String> {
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
            // Reject literal blocked IP hosts immediately before touching the HTTP transport.
            let stripped = host.trim_start_matches('[').trim_end_matches(']');
            if let Ok(ip) = stripped.parse::<IpAddr>()
                && is_blocked_ip(ip)
            {
                return Err(format!(
                    "destination IP `{ip}` is blocked by private-network SSRF policy"
                ));
            }
        }

        Ok(parsed)
    }
}

/// Removes any embedded `user:pass@` credentials from a URL before placing it in response metadata.
#[must_use]
pub(crate) fn redact_url_credentials(raw_url: &str) -> String {
    let Ok(mut parsed) = Url::parse(raw_url) else {
        return raw_url.to_owned();
    };

    if parsed.username().is_empty() && parsed.password().is_none() {
        return raw_url.to_owned();
    }

    let _ = parsed.set_username("");
    let _ = parsed.set_password(None);
    parsed.to_string()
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

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn blocks_private_loopback_metadata_and_mapped_ipv6_addresses() {
        let blocked = [
            "127.0.0.1",
            "10.0.0.5",
            "172.16.10.1",
            "192.168.1.1",
            "169.254.169.254",
            "100.64.0.1",
            "0.0.0.0",
            "::1",
            "fc00::1",
            "fd12:3456::1",
            "fe80::1",
            "::ffff:127.0.0.1",
            "::ffff:169.254.169.254",
        ];

        for raw in blocked {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }

        let allowed = ["93.184.216.34", "1.1.1.1", "2606:4700:4700::1111"];
        for raw in allowed {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(!is_blocked_ip(ip), "expected {raw} to be allowed");
        }
    }

    #[test]
    fn enforces_schemes_allowlist_ssrf_and_redacts_url_credentials() {
        let policy = OutboundHttpPolicy {
            block_private_networks: true,
            allowed_hosts: vec!["api.example.com".to_owned(), "*.trusted.test".to_owned()],
            ..OutboundHttpPolicy::default()
        };

        assert!(policy.validate_url_preflight("file:///etc/passwd").is_err());
        assert!(
            policy
                .validate_url_preflight("https://evil.example.org/x")
                .is_err()
        );
        assert!(
            policy
                .validate_url_preflight("https://sub.trusted.test/ok")
                .is_ok()
        );

        let ssrf_only = OutboundHttpPolicy::strict_production();
        assert!(
            ssrf_only
                .validate_url_preflight("http://127.0.0.1:8080/a")
                .is_err()
        );
        assert!(
            ssrf_only
                .validate_url_preflight("http://169.254.169.254/latest/meta-data/")
                .is_err()
        );
        assert!(
            ssrf_only
                .validate_url_preflight("http://[::1]:8080/a")
                .is_err()
        );

        assert_eq!(
            redact_url_credentials("https://alice:supersecret@api.example.com/v1?ok=1"),
            "https://api.example.com/v1?ok=1"
        );
    }

    #[test]
    fn rejects_header_crlf_and_nul_injection() {
        let bad = BTreeMap::from([("x-test".to_owned(), "ok\r\nX-Injected: yes".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&bad).is_err());

        let bad_nul = BTreeMap::from([("x-test".to_owned(), "ok\0value".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&bad_nul).is_err());

        let good = BTreeMap::from([("x-test".to_owned(), "clean-value".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&good).is_ok());
    }
}
