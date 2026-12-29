---
name: laravel-rust-bridge
description: "Use when building, optimizing, securing, or registering Rust extensions or Tokio sidecar modules for Laravel 11-13 and PHP 8.2-8.6 with olgunozoktas/laravel-rust-bridge (ext-php-rs, SidecarModule, RustModuleDefinition, NativeModuleDefinition, SidecarManager)."
---

# Laravel Rust Bridge Extension Builder (`v0.14.0`)

Build fast, memory-safe, SOLID Rust extensions for Laravel 11–13 and PHP 8.2–8.6 without adding domain code to the bridge core (`src/` or `rust/sidecar/`).

## 1. Choose the transport first

Pick `ext-php-rs` or a Tokio sidecar before you write Rust code.

- **Use `ext-php-rs` (in-process native extension)** when the crate runs synchronous CPU work on bytes or strings and needs sub-millisecond FFI latency. Measured `v0.14.0` on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`): `163.26 ms` vs `650.41 ms` PHP GD (`3.98x` mean, `5.09x` p95) at `effort=4`, `87.82 ms` vs `610.08 ms` GD (`6.95x` mean, `12.66x` p95) at `effort=2`, and opaque `RGBA8 → RGB8` in-place compaction (`171.13 ms` vs `260.41 ms` `v0.13.0`, `-25%` pixel RAM; macOS `arm64` reference: `35.51 ms` vs `146.23 ms` GD, `+55 µs` FFI overhead).
- **Use a Tokio sidecar (`laravel_rust_bridge_sidecar`)** when the crate needs async I/O, Tokio, persistent connection pools, high concurrency, process isolation, or first-party `laravel-rust`. Measured `v0.14.0` on Linux `x86_64`: `100,000 × 1s` tasks finished in `1,201.9 ms` at `42.37 MB` RSS (`384 B/job`, `45.3x` smaller than PHP Fibers at `10k`), `200 × 100ms` HTTP requests ran `6.16x` faster (`189.6 ms` vs `1,167.0 ms`) with `13.2x` less PHP CPU than `curl_multi`, word-aligned `zeroize_slice` scrubs `4 MiB` in `265.50 µs` (`7.93x` faster, `15.80 GB/s`), and reusable static error-handler closures cut PHP hook overhead `2.24x`.
- Never spawn a Tokio runtime inside an `ext-php-rs` function; move async crates to a Tokio sidecar instead.
- Never send multi-megabyte raw binary files inside JSON sidecar frames; process raw bytes in `ext-php-rs` or pass local file paths instead.

## 2. Keep domain code separate from bridge core

- Put pure Rust domain logic in its own library crate (`rust/core/`) with zero `ext-php-rs` or sidecar dependencies so `cargo test --release` and benchmarks run directly without PHP.
- Keep `src/` and `rust/sidecar/` free of domain logic. Register standalone extensions from their own `ServiceProvider` using `RustBridge::registerNativeModule()`, `RustBridge::registerSidecar()`, and `RustBridge::registerSidecarModule()`.
- Follow SOLID plugin boundaries: expose one typed PHP contract per module, use `final readonly` DTOs for inputs and outputs, and never add domain branches inside `BridgeManager`.
- **Laravel Octane multi-tenancy (`v0.14.0`):** `BridgeManager::module()`, `BridgeManager::sidecar()`, and `SidecarManager::connection()` auto-resolve the active Octane sandbox via `Container::getInstance()` while keeping root `$this->app` immutable. Pass a `Closure(Application): string` for `SidecarModuleDefinition::$sidecarConnection` whenever tenants can override connection names per request; if a sandbox binds a distinct inner `SidecarTransport::class` while `circuit_breaker.enabled = true`, `SidecarManager` automatically wraps it in a sandbox-scoped `CircuitBreakerTransport`. Never bind config-derived validators or per-request services with `singleton()` if tenants can override config (use `bind()` as in `ImageVariantsServiceProvider`); `RustBridgeServiceProvider` automatically clears cloned root transport singletons on `RequestReceived`/`TaskReceived`/`TickReceived` and disconnects+forgets sandbox-bound transports on `RequestTerminated`/`TaskTerminated`/`TickTerminated`.

## 3. Build an optimized `ext-php-rs` extension

Read [references/ext-php-rs-optimization.md](references/ext-php-rs-optimization.md) before writing `ext-php-rs` Rust or PHP adapter code.

1. Export `<ext>_version()`, `<ext>_abi_version()`, and feature `#[php_function]` bindings in a thin `cdylib` crate.
2. Wrap EVERY `#[php_function]` entry point — including `<ext>_version()` and `<ext>_abi_version()` — in `std::panic::catch_unwind(AssertUnwindSafe(...))` returning `PhpResult<T>` so a panic never unwinds across the Zend Engine C ABI.
3. Accept binary inputs via `BinarySlice<'_, u8>` and return owned bytes via `Binary<u8>` to avoid UTF-8 validation and extra copies.
4. Validate byte size, dimensions, target variants, and aggregate output pixel limits BEFORE decoding pixels or allocating large buffers in both PHP and Rust, using clamped effective `ImageLimits` getters (`effective_max_source_width`, `effective_max_source_height`, `effective_max_source_pixels`, `effective_max_variants`, `effective_max_total_output_pixels`).
5. Register the module in `ServiceProvider::boot()` with `NativeModuleDefinition` and `NativeExtensionSpec::forExtension(...)`, plus a PHP fallback factory when `auto` mode applies.

## 4. Build an optimized Tokio sidecar module

Read [references/sidecar-optimization.md](references/sidecar-optimization.md) before writing a sidecar daemon or PHP sidecar client.

1. Embed the `laravel-rust-bridge-sidecar` library crate and implement the `SidecarModule` trait (`name()`, `actions()`, `handle()` / `handle_raw_held()`).
2. Register modules on `ModuleRegistry` and call `serve_with_config(&config, registry).await` to inherit constant-time auth, immediate pre-await `auth_token` + raw-frame scrubbing via word-aligned `zeroize_slice`, single-pass `BoundedFrameWriter` CR/LF enforcement, fail-closed non-loopback TCP guards, atomic `0600` Unix sockets, strict `\n`-terminated NDJSON framing, AnTT-verified `4 MiB` `LineBuf` growth caps (`next_line_buf_capacity`), connection semaphores, and `system.health` with `"security"` telemetry.
3. Redact secrets as `[REDACTED]` in Rust `fmt::Debug` (including `HttpBatchItemResponse.error_message`) and PHP `__debugInfo()` (`SidecarCall`, `SidecarReply`, `SidecarTransport`, `SidecarEndpointConfig`, `HttpBatchRequest`, `HttpBatchResponse`) and annotate sensitive parameters (`$authToken`, `$payload`, `$result`, `$body`, `$calls`, `$url`, `$headers`, `$rawLine`, `$frame`, `$slice`) with `#[\SensitiveParameter]`.
4. Keep `laravel-rust` pinned to an exact verified version (`=0.1.4`, `default-features = false`), install `SafeDnsResolver` plus `OutboundHttpPolicy` (fail-closed IANA Global Unicast `2000::/3` IPv6 allowlist after IPv4-mapped/embedded checks, dot-label host allowlist validation, and `--user-agent`/`--max-response-bytes > 0`/`--max-batch-timeout-ms`/`--max-response-headers-bytes` CLI guards), and reject ASCII control characters (`[\x00-\x1F\x7F]`) in URLs before `Url::parse()`.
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
