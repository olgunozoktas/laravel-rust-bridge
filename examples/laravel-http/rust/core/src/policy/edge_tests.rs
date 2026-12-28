//! Edge cases of the outbound policy: allowlist matching, URL and header refusals, and IPv4/IPv6 range limits.

use std::collections::BTreeMap;
use std::net::IpAddr;

use super::*;

fn blocked(raw: &str) -> bool {
    is_blocked_ip(raw.parse::<IpAddr>().expect("valid IP literal"))
}

#[test]
fn defaults_allow_private_targets_and_cap_bodies_and_batches() {
    let policy = OutboundHttpPolicy::default();
    assert!(!policy.block_private_networks);
    assert!(policy.allowed_hosts.is_empty());
    assert_eq!(policy.max_batch_size, 1024);
    assert_eq!(policy.max_request_body_bytes, 4 * 1024 * 1024);
    assert_eq!(policy.max_response_body_bytes, 8 * 1024 * 1024);
    assert!(
        policy
            .validate_url_preflight("http://127.0.0.1:8080/")
            .is_ok()
    );

    let strict = OutboundHttpPolicy::strict_production();
    assert!(strict.block_private_networks);
    assert_eq!(strict.max_batch_size, policy.max_batch_size);
}

#[test]
fn allowlist_matches_exact_hosts_and_true_subdomains_only() {
    let policy = OutboundHttpPolicy {
        allowed_hosts: vec![" API.Example.com ".to_owned(), "*.trusted.test".to_owned()],
        ..OutboundHttpPolicy::default()
    };

    for allowed in [
        "https://api.example.com/v1",
        "https://API.EXAMPLE.COM/v1",
        "https://a.trusted.test/",
        "https://deep.a.trusted.test/",
    ] {
        assert!(
            policy.validate_url_preflight(allowed).is_ok(),
            "{allowed} must be allowed"
        );
    }

    for refused in [
        "https://trusted.test/",             // the wildcard needs a subdomain
        "https://eviltrusted.test/",         // no dot before the suffix
        "https://api.example.com.evil.org/", // suffix attack on an exact entry
        "https://example.com/",
    ] {
        let error = policy
            .validate_url_preflight(refused)
            .expect_err("host must be refused");
        assert!(
            error.contains("is not in the outbound allowlist"),
            "{error}"
        );
    }
}

#[test]
fn preflight_names_the_reason_for_a_bad_url_or_scheme() {
    let policy = OutboundHttpPolicy::default();

    let invalid = policy
        .validate_url_preflight("not a url")
        .expect_err("invalid");
    assert!(invalid.starts_with("invalid URL:"), "{invalid}");

    for scheme in ["ftp", "file", "gopher", "javascript"] {
        let error = policy
            .validate_url_preflight(&format!("{scheme}://example.com/x"))
            .expect_err("scheme must be refused");
        assert_eq!(
            error,
            format!("scheme `{scheme}` is not permitted (only http and https are allowed)")
        );
    }

    let strict = OutboundHttpPolicy::strict_production();
    let ip = strict
        .validate_url_preflight("http://10.1.2.3/")
        .expect_err("private");
    assert_eq!(
        ip,
        "destination IP `10.1.2.3` is blocked by private-network SSRF policy"
    );
    // A public literal IP and a hostname pass the preflight; DNS answers are checked later by the resolver.
    assert!(strict.validate_url_preflight("http://1.1.1.1/").is_ok());
    assert!(
        strict
            .validate_url_preflight("https://example.com/")
            .is_ok()
    );
}

#[test]
fn header_check_refuses_blank_names_and_control_characters_in_names() {
    for (name, value) in [
        ("", "v"),
        ("   ", "v"),
        ("x-a\r\nx-b", "v"),
        ("x-a\0", "v"),
        ("x-a", "line\nbreak"),
    ] {
        let headers = BTreeMap::from([(name.to_owned(), value.to_owned())]);
        let error = OutboundHttpPolicy::validate_headers(&headers).expect_err("must be refused");
        assert!(
            error.contains("contains invalid control characters"),
            "{error}"
        );
    }

    assert!(OutboundHttpPolicy::validate_headers(&BTreeMap::new()).is_ok());
}

#[test]
fn redaction_keeps_urls_without_credentials_and_unparsable_text_unchanged() {
    assert_eq!(
        redact_url_credentials("https://example.com/a?b=1"),
        "https://example.com/a?b=1"
    );
    assert_eq!(redact_url_credentials("not a url"), "not a url");
    assert_eq!(
        redact_url_credentials("https://token@example.com/"),
        "https://example.com/"
    );
}

#[test]
fn ipv4_range_edges_are_blocked_or_allowed_exactly() {
    for raw in [
        "100.64.0.0",
        "100.127.255.255",
        "198.18.0.1",
        "198.19.255.255",
        "255.255.255.255",
        "224.0.0.1",
        "192.0.2.10",
        "198.51.100.7",
        "203.0.113.9",
        "0.1.2.3",
        "172.31.255.255",
    ] {
        assert!(blocked(raw), "expected {raw} to be blocked");
    }

    for raw in [
        "100.63.255.255",
        "100.128.0.0",
        "198.17.255.255",
        "198.20.0.0",
        "172.32.0.1",
        "8.8.8.8",
    ] {
        assert!(!blocked(raw), "expected {raw} to be allowed");
    }
}

#[test]
fn ipv6_special_ranges_are_blocked_and_public_addresses_allowed() {
    for raw in [
        "::",
        "100::1",
        "100:0:0:1::1",
        "5f00::1",
        "ff02::1",
        "fe00::1",
        "febf::1",
        "fdff::1",
        "::ffff:10.0.0.1",
        "::ffff:192.168.0.1",
        "2001:1::1",
        "2001:2::1",
        "2001:10::1",
        "2001:20::1",
        "3fff::1",
    ] {
        assert!(blocked(raw), "expected {raw} to be blocked");
    }

    for raw in [
        "::ffff:8.8.8.8",
        "2001:200::1",
        "2a00:1450:4001::200e",
        "3fff:1000::1",
    ] {
        assert!(!blocked(raw), "expected {raw} to be allowed");
    }
}
