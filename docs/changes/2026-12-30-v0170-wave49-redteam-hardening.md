# 2026-12-30 — Wave 49 (`v0.17.0`): Zero-Trust Red-Team Hardening & Octane/Redaction Parity

## Summary

Fixes all 6 verified findings from the Wave 49 Zero-Trust Red-Team Audit across PHP Octane container isolation, lockstep Rust+PHP URL credential redaction, sidecar RPC `fmt::Debug` redaction, and bounded HTTP batch JSON serialization, backed by 52 TLA+/TLC safety invariants, 89 AnTT Polyglot proofs, 195 Rust tests, 279 PHP Pest tests with native `.so`, and fresh uncontended Linux `x86_64` benchmarks.

## Changes

1. **P1-1 — Octane `SidecarTransportInterface::class` extender infinite recursion / OOM (`src/Support/ContainerInspector.php`, `src/Sidecar/SidecarManager.php`, `src/RustBridgeServiceProvider.php`):**
   - Split `ContainerInspector::hasDistinctBinding()` into `hasDistinctBindingDefinition()` (replaced bindings/aliases) and `hasDistinctExtenders()` (extenders).
   - Added a per-sandbox re-entry guard (`$resolvingDefaultInterface`), `resolveSandboxDefaultBaseTransport()`, and tracked sandbox transport cleanup in `SidecarManager`, plus a `resolving(SidecarTransportInterface::class)` tracking hook in `RustBridgeServiceProvider`.
   - `$sandbox->extend(SidecarTransportInterface::class, ...)` now resolves a fresh sandbox-isolated base transport (never root's singleton), applies extenders once without infinite recursion, and disconnects the resulting transport on `RequestTerminated`.
2. **P1-2 — Octane `CircuitBreakerTransport::class` extender root singleton leak & cross-tenant socket teardown (`src/RustBridgeServiceProvider.php`):**
   - Gated `CircuitBreakerTransport::class` on `! ContainerInspector::hasDistinctBinding($app, $this->app, CircuitBreakerTransport::class)` and `SidecarTransport::class` on `! $this->hasDistinctSandboxOverride($app, CircuitBreakerTransport::class)`.
   - Added private `buildSidecarTransport()` helper so sandbox-isolated `CircuitBreakerTransport` instances wrap a fresh sandbox-isolated inner `SidecarTransport` directly whenever `SidecarTransport::class` has no distinct sandbox override — preventing `RequestTerminated` from ever closing root's live persistent socket.
3. **P1-3 — Lockstep Rust & PHP URL credential redaction bypasses (`examples/laravel-http/rust/core/src/policy.rs`, `examples/laravel-http/src/Data/HttpBatchRequest.php`):**
   - Skipped ASCII `\t` (`0x09`) alongside `\r`/`\n` in `crlf_authority_continuation_end()` / `crlfAuthorityContinuationEnd()` to match WHATWG URL stripping while keeping `' '` as a prose boundary.
   - Restricted chained `://` boundaries in `malformed_authority_scan_end()` / `authorityScanBound()` to valid non-empty RFC 3986 scheme prefixes (`[A-Za-z][A-Za-z0-9+.-]*`), closing schemeless `://` userinfo bypasses (`https://alice:secret ://foo@example.com/v1`, `https://alice:secret\t://foo@example.com/v1`).
4. **P2-4 — Sidecar protocol `fmt::Debug` redaction (`rust/sidecar/src/protocol.rs`):**
   - Redacted `RpcRequest::payload` as `"[REDACTED]"` and implemented manual `fmt::Debug` on `RpcResponse` (redacting non-`None` `result`) and `RawRpcResponse` (redacting `result`), matching PHP `SidecarCall`/`SidecarReply::__debugInfo()`.
5. **P2-5 — Bounded HTTP batch JSON serialization (`examples/laravel-http/rust/core/src/{budget,lib}.rs`, `examples/laravel-http/rust/sidecar/src/{module,main}.rs`):**
   - Exposed `json_text_len` and cached `#[serde(skip)] HttpBatchItemResponse::body_json_len` during HTTP body budget accounting (`effective_body_json_len()`).
   - Passed `config.common.max_response_bytes` into `LaravelHttpModule::with_max_response_bytes()`, pre-sized with saturating JSON-escaped lengths bounded by `max_response_bytes`, failed fast on oversized batches (`0.29 µs`, `0 B` allocated, `138,279x` faster than serializing `20 MiB`), and serialized through an `#[inline]` `BoundedJsonWriter` capped at `max_response_bytes` (`-31.4%` peak heap on escape-heavy `2 MiB` JSON batches).
6. **P2-6 — Same-line host-only URL + prose email preservation (`examples/laravel-http/rust/core/src/policy.rs`, `examples/laravel-http/src/Data/HttpBatchRequest.php`):**
   - Added `looks_like_trailing_userinfo()` / `looksLikeTrailingUserinfo()` and bounded PHP `@parse_url()` inspection to the URL token so `"error connecting to https://api.service.internal (contact ops@example.com for help)"` and variants remain intact without regressing malformed userinfo stripping.

## Verification

- TLA+ / TLC: **52 domain safety invariants** (`4/4` fixed configs `0` errors; **`51/51`** buggy counterexamples exit 12 — including Wave 49 `NoExtenderRecursion` and `NoRootSocketTeardownOnBreakerExtend`, `ClientConnectionPool.tla`: `402,866` states / `141,421` distinct)
- AnTT Polyglot: **89 proofs** (`26` contracts, `63` arithmetic guards, `0` refused, `0` error diagnostics)
- Rust: `cargo fmt --all --check`, `cargo clippy --workspace --all-targets -- -D warnings`, `cargo test --release --workspace` (**195/195** passed)
- PHP: `php -l` clean on all modified PHP files; `php -d extension=./target/release/liblaravel_rust_image_variants.so vendor/bin/pest` (**279/279** passed, `3,039` assertions)
