# 2026-12-30 — Wave 47 (`v0.15.0`): Single-Pass Wire Lexer, InvalidData Buffer Flush, Multi-Value Headers, IPv4-Compat/Double-Dot Policy & Transport Caps

Closes GitHub Issue #53 (Milestone #11).

## Summary of Changes

1. **Single-Pass `RawValue` Wire Dispatch (`rust/sidecar/src/protocol.rs`, `rust/sidecar/src/server/connection.rs`):**
   - Replaced `payload_range: Option<(usize, usize)>` in `PreparedWireDispatch::Async` with `payload: Option<Box<RawValue>>` created via `ToOwned::to_owned()` (pure `memcpy`, zero second JSON lexing pass) ONLY after authentication, `MAX_REQUEST_ID_BYTES`, and module lookup succeed.
   - Eliminated the redundant `serde_json::from_str::<&RawValue>(payload_str)?` re-lex in `execute_prepared_wire_dispatch()`.
   - Scrubs 100% of `line_buf` immediately before awaiting any async module future, preserving duplicate envelope key checks and recursion depth limits.
   - Measured **`1.39x` faster** (`1.60x` p95, `38.77 µs → 27.92 µs`, `136.2 MiB/s`) on 4 KiB RPC frames, **`1.27x` faster** at 64 KiB (`1.26x` on Value dispatch), and **`1.31x` faster** at 256 KiB.

2. **`InvalidData` `write_buf` Structured Error Flush (`rust/sidecar/src/server/connection.rs`):**
   - Flushes `write_buf` immediately with a structured `SERIALIZATION_ERROR` frame (plus any prior buffered pipelined replies) whenever `append_wire_response` or `append_response` hits `InvalidData` or an I/O error before closing/continuing, preventing abrupt EOF and lost pipelined responses.

3. **Multi-Value Response Headers & Duplicate Conflicting `Content-Type` Smuggling Defense (`examples/laravel-http/`):**
   - Preserves repeated response headers (`Set-Cookie` joined by `\n`; `Link`, `Vary`, etc. joined by `, ` per RFC 9110 §5.3) in `headers` AND losslessly in `header_values: BTreeMap<String, Vec<String>>` (`HttpBatchItemResponse::all_header_values()`, PHP `HttpBatchResponse::$headerValues` & `headerValues()`), with `[REDACTED]` debug redaction in both Rust and PHP, full `ByteBudget` accounting, and zero wire overhead on single-value responses (`skip_serializing_if = "BTreeMap::is_empty"`).
   - Rejects outgoing requests with duplicate `Content-Type` keys or conflicting `content_type` vs header values, skips adding a duplicate `Content-Type` header on the wire when `body` is present, and rejects incoming responses with duplicate conflicting `Content-Type` headers (`error_kind: "invalid_response_headers"`).

4. **Double-Dot Allowlist Rejection & Unconditional `::/96` IPv4-Compatible IPv6 Block (`examples/laravel-http/rust/core/src/policy.rs`):**
   - Strips at most ONE trailing FQDN root dot and rejects any `..` double-dot hostname or allowlist pattern (`a..example.com`, `example.com..`, `*.example.com..`) in both `is_valid_host_pattern()` and `host_matches_allowlist()`.
   - Blocks deprecated RFC 4291 IPv4-compatible IPv6 (`::/96`, including `::`, `::1`, `::127.0.0.1`, `::169.254.169.254`, and `::8.8.8.8`) unconditionally while enforcing IPv4 SSRF checks on `::ffff:0:0/96`, `64:ff9b::/96`, `::ffff:0:0:0/96`, and `2002::/16` (`16.21 ns/op`, `61.67 M ops/s`).

5. **Strict `\r`/`\n`/`\0` Preflight in `LaravelRustHttpClient` (`examples/laravel-http/src/LaravelRustHttpClient.php`):**
   - Rejects control characters (`[\x00-\x1F\x7F]` on URL; `\r`/`\n`/`\0` on method, `contentType`, and header names/values), blank header names, and duplicate/conflicting `Content-Type` headers before crossing the sidecar boundary.

6. **Explicit Clamped `max_input_bytes` Cap (`examples/image-variants/`):**
   - Added `MAX_ALLOWED_INPUT_BYTES` (`128 MiB`), AnTT-verified `clamp_max_input_bytes_limit()`, and `ImageLimits::effective_max_input_bytes()` in Rust core (`limits.rs`, `decode_once()`).
   - Enforced clamped `max_input_bytes` at the top of `ext-php-rs` `run_generate_webp_variants()` before iterating `widths`, and clamped `ImageInputValidator::$maxInputBytes` to `MAX_ALLOWED_INPUT_BYTES` while guarding `validateImageHeader()` before `getimagesizefromstring()` (`0.13 µs/op` rejection on 40 MiB input).

7. **Bounded Chunked `fgets()` Reads (`src/Sidecar/SidecarTransport.php`):**
   - Added AnTT-verified `SidecarTransport::effectiveReadChunkSize()` bounding each `fgets()` call to `min(64 KiB, ($limit + 1) - strlen($line))` (and capped `stream_set_chunk_size`/`stream_set_read_buffer` accordingly), guarded empty chunk returns, and verified `stream_set_blocking($stream, true)` restoration in `isStreamReusable()`.

## Verification

- `cargo fmt --all --check`: PASS
- `cargo clippy --workspace --all-targets -- -D warnings`: PASS (0 warnings)
- `cargo test --release --workspace --exclude laravel-rust-image-variants-ext`: **188/188 passed**
- `php -d extension=./target/release/liblaravel_rust_image_variants.so vendor/bin/pest`: **269/269 passed** (2,817 assertions)
- `php vendor/bin/pest`: **262 passed, 7 skipped, 0 failed**
- `antt verify src rust examples --no-cache --trust-repo`: **78 proved** (`25` contracts, `53` arithmetic guards, `0` refused, `0` error diagnostics)
