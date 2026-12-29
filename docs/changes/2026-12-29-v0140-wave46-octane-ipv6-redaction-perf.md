# 2026-12-29 — v0.14.0: Octane Sandbox CB Isolation, IPv6 Global Allowlist, Redaction & Hot-Path Perf (Wave 46)

## Context

Wave 46 (`Issue #52`, `Milestone #10`) resolves seven zero-trust red-team security & protocol findings (`F1`–`F7`) and ships four measured hot-path performance optimizations across the PHP bridge, Tokio sidecar runtime, HTTP sidecar, async fanout, and image variants crates.

## Summary of Changes

- **F1 [HIGH] Octane sandbox `SidecarTransport::class` override under `circuit_breaker.enabled = true` (`src/Sidecar/SidecarManager.php`):**
  - When `$name === 'default'` and `$sandboxConfig->circuitBreakerEnabled` is `true` with no distinct sandbox `CircuitBreakerTransport::class` bound, `SidecarManager::connection()` now checks `resolveDistinctSandboxTransport($container, SidecarTransport::class)` and wraps that sandbox inner transport in a sandbox-scoped `CircuitBreakerTransport` (Decorator pattern), caching it in `$this->sandboxTransports[$container]['default']` instead of delegating to root.
- **F2 [HIGH] Dynamic `Closure` `sidecarConnection` (`src/Modules/SidecarModuleDefinition.php`, `examples/laravel-http/src/LaravelHttpServiceProvider.php`, `examples/async-fanout/src/AsyncFanoutServiceProvider.php`):**
  - `SidecarModuleDefinition::__construct()` now accepts `string|Closure $sidecarConnection = 'default'` with `resolveSidecarConnection(Application $app): string` used in `resolve()` and `diagnose()`; both example providers pass dynamic config-reading closures.
- **F3 [HIGH] Fail-closed IPv6 Global Unicast (`2000::/3`) SSRF allowlist (`examples/laravel-http/rust/core/src/policy.rs`):**
  - Preserves `to_ipv4_mapped()` and `embedded_ipv4()` first (keeping allowed public `64:ff9b::8.8.8.8`, `::ffff:0:8.8.8.8`, `2002:808:808::1`), then blocks any IPv6 address outside IANA Global Unicast `2000::/3` (`(segments[0] & 0xe000) != 0x2000`) plus `2001::/23`, `2001:db8::/32`, and `3fff::/20`.
- **F4 [MEDIUM] Secret redaction & early zeroization:**
  - `HttpBatchItemResponse::fmt::Debug` scrubs `error_message` via `policy::scrub_error_credentials(m, "", "")`.
  - Fixes space+`/` credential leak in Rust `scrub_error_credentials()`, CRLF+`/` credential leaks in both Rust `crlf_authority_continuation_end()` and PHP `HttpBatchRequest::crlfAuthorityContinuationEnd()`, and WHATWG `Url::parse` control-char stripping bypass in `redact_url_credentials()` while preserving query `@` and multiline prose (`\ncontact ops@example.com`).
  - Immediately zeroizes owned `auth_token` right after `self.auth.verify(...)` in `rust/sidecar/src/protocol.rs` and scrubs all non-payload raw frame bytes in `line_buf` before awaiting slow async module futures in `rust/sidecar/src/server/connection.rs`.
  - Adds `#[\SensitiveParameter]` on `HttpBatchRequest::__construct($body)`, `HttpBatchRequest::postJson($payload)`, and `SidecarReply::success($result)`, plus `SidecarReply::__debugInfo()` redacting `$value` as `'[REDACTED]'`.
- **F5–F7 CLI, protocol, config-key & direct-API hardening:**
  - Rejects leading `.` and empty DNS labels in `is_valid_host_pattern()`.
  - Validates `--user-agent` via `OutboundHttpPolicy::validate_header_value()`, rejects `--max-response-bytes 0`, and exposes `--max-batch-timeout-ms` and `--max-response-headers-bytes` in `laravel-rust-http-sidecar`.
  - Masks `async-fanout` `checksum` to 63 bits (`& (i64::MAX as u64)`) for lossless PHP signed 64-bit `int` decoding; updates `docs/protocol-v1.md` with all error codes (`INVALID_PAYLOAD`, `SERIALIZATION_ERROR`, `BUSY`, `RUNTIME_ERROR`), server close-connection rules, and `"security"` health summary; aligns trimmed config keys in `SidecarManager`; exposes and uses clamped effective `ImageLimits` getters consistently across `limits.rs` and `lib.rs`.
- **Measured Performance Upgrades (`Perf-1`..`Perf-4`):**
  - `zeroize_slice` (`align_to_mut::<usize>()`): 4 MiB `2,105.03 µs → 265.50 µs` (**`7.93x`**, `15.80 GB/s`); 64 KiB `28.15 µs → 4.07 µs` (**`6.92x`**).
  - Eliminated duplicate CR/LF scan on `handle_raw_held` + pre-sized `LaravelHttpModule::run_raw()` JSON buffer.
  - Reusable static error-handler closures in `SidecarTransport` and `PipelinedExchange` (`100k` hook cycles: `22.33 ms → 9.96 ms`, **`2.24x`**, zero per-RPC closures, zero GC cycles; persistent TCP RTT `144.36 µs → 131.14 µs`).
  - Opaque `RGBA8 → RGB8` in-place compaction (`1920x1080` opaque RGBA8 PNG → `[768, 960, 1536]` WebP `effort = 4`: `260.41 ms` pre-patch / `183.49 ms` same-build A/B → **`171.13 ms`**, `-25%` pixel RAM).

## Verification

- **TLA+ / TLC:** `ClientConnectionPool.tla` (`client-pool-fixed.cfg`: **68,667 states / 25,236 distinct**, depth 13, 0 errors; **11/11** `client-pool-buggy-*.cfg` exit 12 including new `client-pool-buggy-octane-inner-override-cb.cfg`).
- **AnTT Polyglot:** **73 proved** (`23` contracts, `50` guards), `0` refused, `0` error diagnostics, `cargo check` PASS, `php -l` PASS.
- **Rust:** `cargo fmt --all --check`, `cargo clippy --workspace --all-targets --offline -- -D warnings` (0 warnings), **184/184** release workspace tests passed, all 3 reference release targets built.
- **PHP:** `php -l` clean on all modified files; **264/264** Pest tests (**2,806 assertions**) passed with newly built `v0.14.0` `liblaravel_rust_image_variants.so`.
