# 2026-12-28 — v0.3.7 (Wave 34): OutboundHttpPolicy SSRF & Sidecar Constant-Time Auth Hardening

- **Outbound HTTP SSRF Hardening (`examples/laravel-http/rust/core/src/policy.rs`):**
  - Blocked `192.0.0.0/24` (IETF Protocol Assignments) and `240.0.0.0/4` (Class E Reserved) in `is_blocked_v4`.
  - Unconditionally blocked RFC 8215 local-use NAT64 `64:ff9b:1::/48` in `is_blocked_v6` because operator-chosen embedding offsets cannot be safely assumed to sit at `/96`.
  - Added RFC 2765 SIIT IPv4-translated (`::ffff:0:0:0/96`) extraction in `embedded_ipv4` so private/metadata targets embedded via SIIT are blocked.
- **Sidecar Constant-Time Auth Hardening (`rust/sidecar/src/auth.rs`):**
  - Updated `constant_time_eq` to iterate across the full `left.len()` (expected secret length) regardless of shorter/empty `right` inputs, preventing secret-length timing leaks while keeping `diff |= left.len() ^ right.len()`.
