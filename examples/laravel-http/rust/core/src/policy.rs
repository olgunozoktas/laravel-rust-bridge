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

/// Default maximum of response body bytes held at the same time by all batches of one bridge (256 MiB).
pub const DEFAULT_MAX_TOTAL_RESPONSE_BYTES: usize = 256 * 1024 * 1024;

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
    /// Maximum response body bytes held at the same time by all running batches of one bridge (all its clones and
    /// all connections). A body that does not fit fails with `response_budget_exceeded`.
    pub max_total_response_bytes: usize,
}

impl Default for OutboundHttpPolicy {
    fn default() -> Self {
        Self {
            block_private_networks: false,
            allowed_hosts: Vec::new(),
            max_batch_size: DEFAULT_MAX_BATCH_SIZE,
            max_request_body_bytes: DEFAULT_MAX_REQUEST_BODY_BYTES,
            max_response_body_bytes: DEFAULT_MAX_RESPONSE_BODY_BYTES,
            max_total_response_bytes: DEFAULT_MAX_TOTAL_RESPONSE_BYTES,
        }
    }
}

/// Maximum per-item HTTP timeout accepted from callers (5 minutes), preventing unbounded socket pinning.
pub const MAX_ITEM_TIMEOUT_MS: u64 = 300_000;

/// Clamps a positive per-item timeout in milliseconds to `max_ms` (formally verified by AnTT).
///
/// @antt requires: ms >= 1 && max_ms >= 1
/// @antt ensures: result >= 1 && result <= max_ms && result <= ms
#[must_use]
pub const fn clamp_timeout_ms(ms: u64, max_ms: u64) -> u64 {
    if ms > max_ms { max_ms } else { ms }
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

    /// Validates a single header value (such as `content_type`) for CR/LF/NUL injection.
    pub(crate) fn validate_header_value(name: &str, value: &str) -> Result<(), String> {
        if value.bytes().any(|b| matches!(b, b'\r' | b'\n' | 0)) {
            return Err(format!(
                "header `{name}` contains invalid control characters"
            ));
        }
        Ok(())
    }

    /// Validates headers for CR/LF/NUL injection before sending.
    pub(crate) fn validate_headers(headers: &BTreeMap<String, String>) -> Result<(), String> {
        for (name, value) in headers {
            if name.trim().is_empty() || name.bytes().any(|b| matches!(b, b'\r' | b'\n' | 0)) {
                return Err(format!(
                    "header `{name}` contains invalid control characters"
                ));
            }
            Self::validate_header_value(name, value)?;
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

/// Scrubs any embedded `scheme://user:pass@` credentials from client error messages.
///
/// First replaces exact occurrences of `raw_url` with `safe_url`, then strips any remaining
/// `scheme://userinfo@host` patterns that `reqwest` or `url` may format into error strings.
#[must_use]
pub(crate) fn scrub_error_credentials(message: &str, raw_url: &str, safe_url: &str) -> String {
    let mut cleaned = if !raw_url.is_empty() && raw_url != safe_url {
        message.replace(raw_url, safe_url)
    } else {
        message.to_owned()
    };

    let mut out = String::with_capacity(cleaned.len());
    let mut cursor = 0;
    while let Some(rel_sep) = cleaned[cursor..].find("://") {
        let sep_idx = cursor + rel_sep;
        let auth_start = sep_idx + 3;
        out.push_str(&cleaned[cursor..auth_start]);

        let rest = &cleaned[auth_start..];
        let auth_end_rel = rest
            .find(|c: char| {
                matches!(
                    c,
                    '/' | '?' | '#' | ' ' | '\t' | '\r' | '\n' | '"' | '\'' | ')' | ']' | '>'
                )
            })
            .unwrap_or(rest.len());
        let authority = &rest[..auth_end_rel];

        if let Some(at_idx) = authority.rfind('@') {
            out.push_str(&authority[at_idx + 1..]);
        } else {
            out.push_str(authority);
        }

        cursor = auth_start + auth_end_rel;
    }

    if cursor == 0 {
        return cleaned;
    }

    out.push_str(&cleaned[cursor..]);
    cleaned = out;
    cleaned
}

/// Returns `true` when `pattern` is a non-degenerate host allowlist entry (`example.com` or `*.example.com`).
#[must_use]
pub fn is_valid_host_pattern(pattern: &str) -> bool {
    let p = pattern.trim().trim_end_matches('.').to_ascii_lowercase();
    if p.is_empty() {
        return false;
    }
    if let Some(suffix) = p.strip_prefix("*.") {
        !suffix.is_empty() && !suffix.contains('*')
    } else {
        !p.contains('*')
    }
}

fn host_matches_allowlist(host: &str, patterns: &[String]) -> bool {
    // Strip trailing FQDN root dot(s) on both host and pattern so `api.example.com.` cannot bypass or desync rules.
    let lower_host = host.trim_end_matches('.').to_ascii_lowercase();
    if lower_host.is_empty() {
        return false;
    }
    patterns.iter().any(|pattern| {
        let p = pattern.trim().trim_end_matches('.').to_ascii_lowercase();
        if p.is_empty() {
            return false;
        }
        if let Some(suffix) = p.strip_prefix("*.") {
            !suffix.is_empty() && lower_host.ends_with(&format!(".{suffix}"))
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
    let [a, b, c, _] = ip.octets();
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
        // IETF Protocol Assignments (192.0.0.0/24)
        || (a == 192 && b == 0 && c == 0)
        // Benchmarking (198.18.0.0/15)
        || (a == 198 && (b == 18 || b == 19))
        // Reserved for future use / Class E (240.0.0.0/4)
        || a >= 240
}

fn is_blocked_v6(ip: Ipv6Addr) -> bool {
    if let Some(v4) = ip.to_ipv4_mapped() {
        return is_blocked_v4(v4);
    }

    if let Some(v4) = embedded_ipv4(ip) {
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
        // Deprecated site-local (fec0::/10)
        || (segments[0] & 0xffc0) == 0xfec0
        // Local-use NAT64 translation prefix (64:ff9b:1::/48, RFC 8215):
        // embedding position is operator-defined, so block unconditionally.
        || (segments[0] == 0x0064 && segments[1] == 0xff9b && segments[2] == 0x0001)
        // Teredo (2001::/32): the tunnel can reach an IPv4 address that this policy never checks
        || (segments[0] == 0x2001 && segments[1] == 0x0000)
        // Documentation (2001:db8::/32)
        || (segments[0] == 0x2001 && segments[1] == 0x0db8)
}

/// Returns the IPv4 address that an IPv6 translation or tunnel prefix carries, so that the IPv4 rules also apply to
/// it: NAT64 `64:ff9b::/96` (RFC 6052), SIIT IPv4-translated `::ffff:0:0:0/96` (RFC 2765), IPv4-compatible `::/96`,
/// and 6to4 `2002::/16`.
fn embedded_ipv4(ip: Ipv6Addr) -> Option<Ipv4Addr> {
    let s = ip.segments();
    let low =
        |hi: u16, lo: u16| Ipv4Addr::new((hi >> 8) as u8, hi as u8, (lo >> 8) as u8, lo as u8);
    if s[0] == 0x0064 && s[1] == 0xff9b && s[2..6] == [0, 0, 0, 0] {
        return Some(low(s[6], s[7]));
    }
    if s[0..4] == [0, 0, 0, 0] && s[4] == 0xffff && s[5] == 0 {
        // RFC 2765 SIIT IPv4-translated (::ffff:0:a.b.c.d)
        return Some(low(s[6], s[7]));
    }
    if s[0..6] == [0, 0, 0, 0, 0, 0] && !(s[6] == 0 && s[7] <= 1) {
        // IPv4-compatible (::a.b.c.d); `::` and `::1` keep their own rules.
        return Some(low(s[6], s[7]));
    }
    if s[0] == 0x2002 {
        return Some(low(s[1], s[2]));
    }
    None
}

#[cfg(test)]
mod edge_tests;

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn hardening_blocks_ipv6_prefixes_that_carry_or_hide_a_private_ipv4() {
        let blocked = [
            "64:ff9b::a00:1",           // NAT64 of 10.0.0.1
            "64:ff9b::a9fe:a9fe",       // NAT64 of 169.254.169.254 (metadata)
            "64:ff9b:1::a00:1",         // local-use NAT64 (RFC 8215)
            "64:ff9b:1::808:808",       // local-use NAT64 (RFC 8215) blocked unconditionally
            "64:ff9b:1:a9fe:a9fe::1",   // local-use NAT64 with non-/96 embedding
            "::ffff:0:127.0.0.1",       // RFC 2765 SIIT of 127.0.0.1
            "::ffff:0:169.254.169.254", // RFC 2765 SIIT of metadata IP
            "::7f00:1",                 // IPv4-compatible 127.0.0.1
            "2002:a00:1::",             // 6to4 of 10.0.0.1
            "2002:a9fe:a9fe::1",        // 6to4 of 169.254.169.254
            "fec0::1",                  // site-local
            "2001::1",                  // Teredo
            "2001:db8::1",              // documentation
            "192.0.0.1",                // IETF Protocol Assignments (192.0.0.0/24)
            "240.0.0.1",                // Class E reserved (240.0.0.0/4)
            "254.255.255.254",          // Class E reserved upper bound
        ];
        for raw in blocked {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }

        let allowed = [
            "64:ff9b::808:808",     // NAT64 of public 8.8.8.8
            "::ffff:0:8.8.8.8",     // RFC 2765 SIIT of public 8.8.8.8
            "2002:808:808::1",      // 6to4 of public 8.8.8.8
            "2001:4860:4860::8888", // public, inside 2001::/16 but outside Teredo
            "2606:4700:4700::1111",
        ];
        for raw in allowed {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(!is_blocked_ip(ip), "expected {raw} to be allowed");
        }
    }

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

    #[test]
    fn wave35_hardens_allowlist_content_type_and_timeout_cap() {
        let policy = OutboundHttpPolicy {
            block_private_networks: false,
            allowed_hosts: vec![
                "api.example.com".to_owned(),
                "*.trusted.test".to_owned(),
                "*.".to_owned(),
                ".".to_owned(),
            ],
            ..OutboundHttpPolicy::default()
        };

        assert!(
            policy
                .validate_url_preflight("https://api.example.com./v1")
                .is_ok()
        );
        assert!(
            policy
                .validate_url_preflight("https://sub.trusted.test./v1")
                .is_ok()
        );
        assert!(
            policy
                .validate_url_preflight("https://evil.org/v1")
                .is_err()
        );
        assert!(
            policy
                .validate_url_preflight("https://evil.org./v1")
                .is_err()
        );

        assert!(
            OutboundHttpPolicy::validate_header_value("content-type", "application/json\r\nX: 1")
                .is_err()
        );
        assert!(
            OutboundHttpPolicy::validate_header_value("content-type", "application/json\0")
                .is_err()
        );
        assert!(
            OutboundHttpPolicy::validate_header_value(
                "content-type",
                "application/json; charset=utf-8"
            )
            .is_ok()
        );

        assert_eq!(clamp_timeout_ms(500, MAX_ITEM_TIMEOUT_MS), 500);
        assert_eq!(
            clamp_timeout_ms(u64::MAX, MAX_ITEM_TIMEOUT_MS),
            MAX_ITEM_TIMEOUT_MS
        );
    }

    #[test]
    fn v050_scrubs_url_credentials_from_error_messages_and_validates_host_patterns() {
        let raw = "https://alice:top-secret-pw@api.example.com/v1?x=1";
        let safe = redact_url_credentials(raw);
        let err = format!("error sending request for url ({raw}): connection refused");
        let scrubbed = scrub_error_credentials(&err, raw, &safe);
        assert!(!scrubbed.contains("top-secret-pw"), "{scrubbed}");
        assert!(!scrubbed.contains("alice:"), "{scrubbed}");
        assert!(
            scrubbed.contains("https://api.example.com/v1?x=1"),
            "{scrubbed}"
        );

        let indirect = "failed connecting to http://bob:pw123@other.host:8080/path (timeout)";
        let scrubbed2 = scrub_error_credentials(indirect, "", "");
        assert!(!scrubbed2.contains("pw123"), "{scrubbed2}");
        assert!(
            scrubbed2.contains("http://other.host:8080/path"),
            "{scrubbed2}"
        );

        assert!(is_valid_host_pattern("api.example.com"));
        assert!(is_valid_host_pattern("*.trusted.test"));
        assert!(!is_valid_host_pattern(""));
        assert!(!is_valid_host_pattern("   "));
        assert!(!is_valid_host_pattern("."));
        assert!(!is_valid_host_pattern("*."));
        assert!(!is_valid_host_pattern("*"));
    }
}
