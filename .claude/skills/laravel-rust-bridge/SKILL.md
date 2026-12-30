---
name: laravel-rust-bridge
description: "Use when building, optimizing, securing, or registering Rust extensions or Tokio sidecar modules for Laravel 11-13 and PHP 8.2-8.6 with olgunozoktas/laravel-rust-bridge (ext-php-rs, SidecarModule, RustModuleDefinition, NativeModuleDefinition, SidecarManager)."
---

# Laravel Rust Bridge Extension Builder (`v0.18.0`)

Build fast, memory-safe, SOLID Rust extensions for Laravel 11–13 and PHP 8.2–8.6 without adding domain code to the bridge core (`src/` or `rust/sidecar/`).

## 1. Choose the transport first

Pick `ext-php-rs` or a Tokio sidecar before you write Rust code.

- **Use `ext-php-rs` (in-process native extension)** when the crate runs synchronous CPU work on bytes or strings and needs sub-millisecond FFI latency. Measured `v0.18.0` on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`): `189.03 ms` vs `698.32 ms` PHP GD (`3.69x` mean, `6.81x` p95; `154.61 ms` Direct Rust) at `effort=4`, `90.56 ms` vs `541.71 ms` GD (`5.98x` mean, `6.18x` p95; `70.14 ms` Direct Rust) at `effort=2`, deterministic pre-decode `max_input_bytes` rejection in `0.13 µs/op` (`131.26 ns/op`), and opaque `RGBA8 → RGB8` in-place compaction (`-25%` pixel RAM; macOS `arm64` reference: `35.51 ms` vs `146.23 ms` GD, `+55 µs` FFI overhead).
- **Use a Tokio sidecar (`laravel_rust_bridge_sidecar`)** when the crate needs async I/O, Tokio, persistent connection pools, high concurrency, process isolation, or first-party `laravel-rust`. Measured `v0.18.0` on Linux `x86_64`: bounded HTTP batch serialization (`BoundedJsonWriter` + cached `body_json_len` capped at `--max-frame-response-bytes`) rejects oversized `20 MiB > 16 MiB` frames in `0.29 µs` (`138,279x` faster, `0 B` alloc) and cuts escape-heavy `2 MiB` peak heap `-31.4%` (`4.01 MiB → 2.75 MiB`), bounded `write_buf` (`next_write_buf_capacity` + `WireResponse::Raw` exact pre-reserve) eliminates `2x` `32 MiB` heap doubling (`1.71x` faster at `16 MiB`: `30.46 ms → 17.81 ms`, `2.00x` less peak heap), non-`HEAD` `Content-Length` fast-reject drops oversized responses before chunk reads with fallible capped `try_reserve_exact`, pipelined `connection.rs` flushes `write_buf` and releases `pending_holds` before awaiting async frames, live persistent `system.health` RTT runs in `126.71 µs` Unix (`106.61 µs` p50) / `131.91 µs` TCP (`104.24 µs` p50), lockstep PHP `redactUrlCredentials` runs in `6.03–9.45 µs/op` (`105.8k–166.0k ops/s`), `has_conflicting_content_type` runs zero-alloc in `108.83 ns/op` (`1.81x` faster), `is_blocked_ip` runs in `16.21 ns/op` (`61.67 M ops/s`), `100,000 × 1s` tasks finish in `1,201.9 ms` at `42.37 MB` RSS (`384 B/job`), `200 × 100ms` HTTP requests run `6.16x` faster (`189.6 ms` vs `1,167.0 ms`) with `13.2x` less PHP CPU than `curl_multi`, and word-aligned `zeroize_slice` scrubs `4 MiB` in `265.50 µs` (`7.93x` faster, `15.80 GB/s`).
- Never spawn a Tokio runtime inside an `ext-php-rs` function; move async crates to a Tokio sidecar instead.
- Never send multi-megabyte raw binary files inside JSON sidecar frames; process raw bytes in `ext-php-rs` or pass local file paths instead.

## 2. Keep domain code separate from bridge core

- Put pure Rust domain logic in its own library crate (`rust/core/`) with zero `ext-php-rs` or sidecar dependencies so `cargo test --release` and benchmarks run directly without PHP.
- Keep `src/` and `rust/sidecar/` free of domain logic. Register standalone extensions from their own `ServiceProvider` using `RustBridge::registerNativeModule()`, `RustBridge::registerSidecar()`, and `RustBridge::registerSidecarModule()`.
- Follow SOLID plugin boundaries: expose one typed PHP contract per module, use `final readonly` DTOs for inputs and outputs, and never add domain branches inside `BridgeManager`.
- **Laravel Octane multi-tenancy (`v0.18.0`):** `BridgeManager::module()`, `BridgeManager::sidecar()`, and `SidecarManager::connection()` auto-resolve the active Octane sandbox via `Container::getInstance()` while keeping root `$this->app` immutable. Pass a `Closure(Application): string` for `SidecarModuleDefinition::$sidecarConnection` whenever tenants can override connection names per request. `ContainerInspector` distinguishes replaced bindings/aliases (`hasDistinctBindingDefinition()`), sandbox-added extenders (`hasDistinctExtenders()`), and root/sandbox extenders (`hasAnyExtenders()`) without invoking closures: `$sandbox->extend(SidecarTransportInterface::class, ...)` uses a per-sandbox re-entry guard + memoized `resolveSandboxDefaultBaseTransport()`, root-only extenders share root's undecorated base once without killing root's socket on `RequestTerminated` (`sandboxUsesRootDefaultBase()`), explicit `sidecars.<name> = null` / `sidecars = null` config revocations fail closed via `findConfiguredSidecar()`, custom root `SidecarPipelineInterface` instances are preserved during sandbox prep, and `$sandbox->extend(CircuitBreakerTransport::class, ...)` builds a fresh sandbox-isolated breaker + inner `SidecarTransport` directly so `RequestTerminated` teardown NEVER closes root's live persistent socket. Never bind config-derived validators or per-request services with `singleton()` if tenants can override config (use `bind()` as in `ImageVariantsServiceProvider`); `RustBridgeServiceProvider` automatically clears cloned root transport singletons on `RequestReceived`/`TaskReceived`/`TickReceived` and disconnects+forgets sandbox-bound transports on `RequestTerminated`/`TaskTerminated`/`TickTerminated`.

## 3. Build an optimized `ext-php-rs` extension

Read [references/ext-php-rs-optimization.md](references/ext-php-rs-optimization.md) before writing `ext-php-rs` Rust or PHP adapter code.

1. Export `<ext>_version()`, `<ext>_abi_version()`, and feature `#[php_function]` bindings in a thin `cdylib` crate.
2. Wrap EVERY `#[php_function]` entry point — including `<ext>_version()` and `<ext>_abi_version()` — in `std::panic::catch_unwind(AssertUnwindSafe(...))` returning `PhpResult<T>` so a panic never unwinds across the Zend Engine C ABI.
3. Accept binary inputs via `BinarySlice<'_, u8>` and return owned bytes via `Binary<u8>` to avoid UTF-8 validation and extra copies.
4. Validate byte size (`effective_max_input_bytes`, hard-clamped to `MAX_ALLOWED_INPUT_BYTES = 128 MiB` via AnTT-verified `clamp_max_input_bytes_limit`), dimensions, target variants, and aggregate output pixel limits BEFORE decoding pixels or allocating large buffers in both PHP and Rust, using clamped effective `ImageLimits` getters (`effective_max_input_bytes`, `effective_max_source_width`, `effective_max_source_height`, `effective_max_source_pixels`, `effective_max_variants`, `effective_max_total_output_pixels`).
5. Register the module in `ServiceProvider::boot()` with `NativeModuleDefinition` and `NativeExtensionSpec::forExtension(...)`, plus a PHP fallback factory when `auto` mode applies.

## 4. Build an optimized Tokio sidecar module

Read [references/sidecar-optimization.md](references/sidecar-optimization.md) before writing a sidecar daemon or PHP sidecar client.

1. Embed the `laravel-rust-bridge-sidecar` library crate and implement the `SidecarModule` trait (`name()`, `actions()`, `handle()` / `handle_raw_held()`).
2. Register modules on `ModuleRegistry` and call `serve_with_config(&config, registry).await` to inherit constant-time auth, single-pass `RawValue` preservation (`prepare_wire_dispatch`), cached `OnceLock` `system.health` (`WireResponse::Raw`) + `RawValue::NULL`, immediate pre-await `auth_token` + full `line_buf` scrubbing via word-aligned `zeroize_slice`, single-pass `BoundedFrameWriter` CR/LF enforcement with AnTT-verified zero-doubling `next_write_buf_capacity()` + exact `WireResponse::Raw` pre-reserve and flushed `InvalidData` `SERIALIZATION_ERROR` frames, fail-closed non-loopback TCP guards, atomic `0600` Unix sockets, strict `\n`-terminated NDJSON framing, AnTT-verified `4 MiB` `LineBuf` growth caps (`next_line_buf_capacity`), hard response/batch ceilings (`256 MiB` response, `10,000` batch calls, `512 MiB` batch responses), bounded PHP `SidecarTransport::effectiveReadChunkSize()` chunked `fgets()` reads, connection semaphores, and `system.health` with `"security"` telemetry. Pass `config.common.max_response_bytes` into modules that pre-serialize `RawValue` outputs (such as `LaravelHttpModule::with_max_response_bytes`) so oversized responses fail fast before allocating past the wire limit.
3. Redact secrets, RPC payloads/results, and non-null HTTP bodies as `[REDACTED]` in Rust `fmt::Debug` (`RpcRequest`, `RpcResponse`, `RawRpcResponse`, `AuthGuard`, `CommonOptions`, `HttpBatchItem`, `HttpBatchItemResponse` including `body`, `error_message`, and `header_values`) and PHP `__debugInfo()` (`SidecarCall`, `SidecarReply`, `SidecarTransport`, `SidecarEndpointConfig`, `HttpBatchRequest`, `HttpBatchResponse` including `body` and `headerValues`) and annotate sensitive parameters (`$authToken`, `$payload`, `$result`, `$body`, `$errorMessage`, `$calls`, `$url`, `$headers`, `$headerValues`, `$rawLine`, `$frame`, `$slice`) with `#[\SensitiveParameter]`.
4. Keep `laravel-rust` pinned to an exact verified version (`=0.1.4`, `default-features = false`), install `SafeDnsResolver` plus `OutboundHttpPolicy` (unconditional `::/96` IPv4-compatible IPv6 blocking, IPv4-mapped `::ffff:0:0/96` & NAT64 `64:ff9b::/96` checks, fail-closed IANA Global Unicast `2000::/3` IPv6 allowlist, strict double-dot/FQDN host allowlist validation, zero-alloc non-ASCII-safe duplicate/conflicting `Content-Type` smuggling rejection, multi-value response header preservation, Rust+PHP lockstep URL credential redaction covering WHATWG `\r`/`\n`/`\t` continuations, schemeless `://`, and host-only prose email preservation, and `--user-agent`/`--max-response-bytes > 0`/`--max-batch-timeout-ms`/`--max-response-headers-bytes` CLI guards), and reject `\r`/`\n`/`\0` and ASCII control characters (`[\x00-\x1F\x7F]`) in URLs/methods/headers before crossing the sidecar boundary.
5. Register dedicated daemons via `RustBridge::registerSidecar('<name>', new SidecarEndpointConfig(...))` (never use `"default"`) and bind the PHP service via `SidecarModuleDefinition` (passing a config-reading `Closure` for `sidecarConnection` when Octane tenants can override it).

## 5. Build and verify before shipping

Run each command and check its exit code (`0` = pass; non-zero = stop and fix):

```bash
# Format & lint check
cargo fmt --all --check
cargo clippy --workspace --all-targets -- -D warnings

# Release build (Linux PHP 8.2, 8.3, 8.4, or 8.5)
PHP_VER=8.4
PHP="/usr/bin/php${PHP_VER}" PHP_CONFIG="/usr/bin/php-config${PHP_VER}" \
  cargo build --release -p <your-ext-crate>

# Release build (macOS Homebrew PHP 8.2-8.5)
PHP=/opt/homebrew/bin/php PHP_CONFIG=/opt/homebrew/bin/php-config \
  LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
  cargo build --release -p <your-ext-crate>

# PHP lint and bridge status check
php -l <changed-php-file>
php -d extension=./target/release/lib<ext>.so artisan rust-bridge:status --no-probe
```

When tests are requested or before a merge:
1. Run pure Rust unit tests: `cargo test --release --workspace`.
2. Run PHP feature tests both with and without `-d extension=...`, overriding extension probes via `RustBridge::overrideDetector('<ext>', ...)` to test `auto`, `native`, `php`, and ABI mismatch paths.
3. Run AnTT Polyglot formal verification (`antt verify src rust --no-cache --trust-repo`) and verify 0 refused / 0 error diagnostics.
4. Benchmark both paths on identical fixtures and report mean wall time, p95 wall time, CPU time, and FFI delta against direct Rust.
