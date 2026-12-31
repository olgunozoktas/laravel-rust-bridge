# v0.20.0 — Wave 52 Zero-Trust Red-Team Hardening (2026-12-30)

- **Milestone / Issue:** Milestone `#16` / Issue `#58`
- **Changes:**
  1. **IPv6 ISATAP SSRF Hardening (`examples/laravel-http/rust/core/src/policy.rs`):** Separated RFC 5214 ISATAP interface-identifier checking (`isatap_embedded_ipv4`) from `embedded_ipv4()` so private embedded IPv4 tails are blocked while **always** falling through to the `2000::/3` Global Unicast and special-purpose IPv6 allowlist (blocking `fe80::5efe:8.8.8.8`, `fd00::5efe:8.8.8.8`, `ff02::5efe:8.8.8.8`, `2001:db8::5efe:8.8.8.8`, `3fff::5efe:8.8.8.8`, etc.).
  2. **Octane Mid-Request Tenant Override Isolation (`src/Sidecar/SidecarManager.php`):** Revalidate cached `$sandboxRootBackedWrappers` and root-backed `$sandboxBaseTransports` against current sandbox config/bindings via `canReuseSandboxRootDefault()`, evicting root-backed cache entries whenever mid-request tenant middleware overrides endpoint/auth config or binds a custom transport.
  3. **Octane `RequestTerminated` Custom Sandbox Transport Tracking (`src/Sidecar/SidecarManager.php`, `src/RustBridgeServiceProvider.php`):** Replaced the coarse per-sandbox `sandboxUsesRootDefaultBase()` skip in `resolving(SidecarTransportInterface::class)` with a one-shot `consumePendingRootBackedResolution()` marker so unrelated custom/non-shared `SidecarTransportInterface` bindings resolved after a root-backed default transport are deterministically disconnected on `RequestTerminated`.
  4. **CRLF + Space Secret Redaction Parity (`examples/laravel-http/rust/core/src/policy.rs`, `examples/laravel-http/src/Data/HttpBatchRequest.php`):** Enabled space-aware CRLF authority continuation redaction for malformed `user:pass\r\npa ss@host` URLs across both Rust (`redact_url_credentials`, `scrub_error_credentials`) and PHP (`HttpBatchRequest::redactUrlCredentials`, `HttpBatchResponse::__debugInfo`) while preserving unrelated prose emails.
- **Verification:**
  - TLA+ / TLC: `docs/formal/wave52-bridge-hardening/Wave52BridgeHardening.tla` (`Fixed.cfg` 0 errors, `3/3` buggy configs caught with exit `12`).
  - Rust (`cargo test --release --manifest-path examples/laravel-http/rust/core/Cargo.toml`): `57/57` PASS; `cargo fmt --all --check` PASS.
  - PHP Pest (`vendor/bin/pest`): full suite PASS; `php -l` PASS.
  - AnTT Polyglot `v2.7.0`: PASS (`0` refused, `0` errors).
