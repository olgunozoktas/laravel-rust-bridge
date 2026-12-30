# 2026-12-30 — Wave 48 (`v0.16.0`): Security, Octane Lazy-Binding Isolation, Zero-Doubling Frame Buffer & AnTT Bounds

Closes GitHub Issue #54 (Milestone #12).

## Summary of Changes

1. **Non-ASCII First `Content-Type` Smuggling Fix & Zero-Alloc Check (`examples/laravel-http/rust/core/src/lib.rs`):**
   - Replaced `count` + `Option<String>` (`to_ascii_lowercase()`) in `has_conflicting_content_type()` with `saw_non_ascii: bool` + zero-alloc `Option<&str>` with `eq_ignore_ascii_case`.
   - Prevents a non-ASCII first `Content-Type` header from returning `false` early when followed by a second `Content-Type` header (ASCII or non-ASCII).
   - Measured **`1.81x` faster** (`196.50 → 108.83 ns/op`, **`9.19 M ops/s`**, `0` heap allocations over 5M iterations).

2. **PHP `HttpBatchRequest::redactUrlCredentials()` Parity with Rust `policy.rs` (`examples/laravel-http/src/Data/HttpBatchRequest.php`):**
   - Mirrored Rust `policy.rs` trailing-authority scanning before `@parse_url()`, closing both verified bypasses: whitespace-after-port `@parse_url()` leniency (`https://alice:8080 pw@example.com/v1`, `https://alice:8080 /secret@example.com/v1`, `https://secret_tok en@example.com/v1`) and space-before-LF CRLF continuations (`https://alice:pa \r\nss@example.com/v1`, `https://alice:8080 \nss@example.com/v1`).
   - Preserves clean URLs with trailing same-line emails, query emails, and unrelated multiline prose (`\ncontact ops@example.com`).

3. **Octane Lazy `singleton()`/`bind()`/`extend()` Sandbox Isolation (`src/Support/ContainerInspector.php`, `src/Sidecar/SidecarManager.php`, `src/RustBridgeServiceProvider.php`):**
   - Added `ContainerInspector::hasDistinctBinding(Application $sandbox, Application $root, string $abstract): bool` comparing `$aliases`, `$bindings`, and `$extenders` via `Closure::bind(..., Container::class)` without invoking closures.
   - Updated `SidecarManager::connection()` and `RustBridgeServiceProvider` singleton closures so lazy tenant overrides on `SidecarTransportInterface::class`, `CircuitBreakerTransport::class`, and `SidecarTransport::class` never silently delegate to root, tracking non-shared `bind()` overrides in `$this->sandboxTransports` for `RequestTerminated` disconnect while unmodified single-tenant sandboxes continue reusing root persistent sockets and circuit breakers.

4. **Bounded Zero-Doubling `write_buf` & Exact `WireResponse::Raw` Pre-Reserve (`rust/sidecar/src/server/connection.rs`):**
   - Added AnTT-verified `next_write_buf_capacity(current_cap, needed, max_cap)` using `reserve_exact` capped at `start_len.saturating_add(max_frame_bytes)` in `BoundedFrameWriter::write()` + `push_frame_newline()`.
   - Pre-reserved exact upper bound (`30 + id_escaped_upper + payload_len`) for fitting `WireResponse::Raw` frames in `append_wire_response()`, skipping pre-reservation for oversized frames.
   - Measured **`1.71x` faster** (`30.46 ms → 17.81 ms` mean, `33.27 ms → 20.28 ms` p95) and **`2.00x` less peak heap** (`32.00 MiB → 16.00 MiB` exact) on `16 MiB` frames.

5. **Zero-Relex `RawValue` Serialization, Cached `system.health` & `RawValue::NULL` (`examples/laravel-http/rust/sidecar/src/module.rs`, `rust/sidecar/src/protocol.rs`):**
   - Replaced redundant `String::from_utf8` + `RawValue::from_string` after `serde_json::to_writer(&mut json_buf, &output)` with documented `SAFETY`-verified `String::from_utf8_unchecked` + `RawValue::from_string_unchecked` (**`1.56x–1.62x` faster** across `64 KiB`, `512 KiB`, and `4 MiB` batches).
   - Cached immutable `system.health` payload in `ModuleRegistry::health_result: OnceLock<Box<RawValue>>` emitted as `WireResponse::Raw` (**`13.45x` faster** in-process serialize: `3.230 µs → 0.240 µs`, **`-5.9%`** live persistent TCP RTT to **`120.95 µs`** mean / **`99.44 µs`** median) and replaced `LazyLock` `NULL_RAW_PAYLOAD` with `RawValue::NULL`.

6. **Hard Response & Batch Ceilings + Tightened AnTT Bounds (`src/Sidecar/SidecarTransport.php`, `src/Data/SidecarEndpointConfig.php`, `src/Sidecar/PipelinedExchange.php`, `rust/sidecar/src/server/connection.rs`, `rust/sidecar/src/cli.rs`):**
   - Enforced `MAX_ALLOWED_RESPONSE_BYTES` (`256 MiB`), `MAX_ALLOWED_BATCH_CALLS` (`10,000`), and `MAX_ALLOWED_BATCH_RESPONSE_BYTES` (`512 MiB`) across PHP and Rust with tightened `@antt` postconditions (`result <= 268435456`) preventing `PHP_INT_MAX` `int → float` `TypeError` on `$limit + 1`.

7. **HTTP Body Redaction & `#[\SensitiveParameter]` Parity (`examples/laravel-http/`):**
   - Redacted non-null `body` as `'[REDACTED]'` in `HttpBatchRequest::__debugInfo()`, `HttpBatchResponse::__debugInfo()`, `HttpBatchItem::fmt`, and `HttpBatchItemResponse::fmt`.
   - Added `#[\SensitiveParameter]` to `$body` and `$errorMessage` on `HttpBatchResponse::__construct`.

## Verification

- `cargo fmt --all --check`: PASS
- `cargo clippy --workspace --all-targets -- -D warnings`: PASS (0 warnings)
- `cargo test --release --workspace`: **192/192 passed**
- `php -d extension=./target/release/liblaravel_rust_image_variants.so vendor/bin/pest`: **274/274 passed** (2,953 assertions)
- `php vendor/bin/pest`: **267 passed, 7 skipped, 0 failed** (2,873 assertions)
- TLA+ / TLC: **50 domain safety invariants** (`4/4` fixed configs `0` errors; **`49/49`** buggy counterexamples exit 12 — including Wave 48 `NoLazyOverrideBypassToRoot` and `WriteBufCapacityBounded`)
- AnTT Polyglot v2.3.0 (`antt verify src/ rust/ examples/ --trust-repo --allow-skipped --no-cache`): **89 proved** (`26` contracts, `63` arithmetic guards, `0` refused, `0` error diagnostics)
