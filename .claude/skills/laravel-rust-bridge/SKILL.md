---
name: laravel-rust-bridge
description: "Use when building, optimizing, securing, or registering Rust extensions or Tokio sidecar modules for Laravel 11-13 and PHP 8.2-8.6 with olgunozoktas/laravel-rust-bridge (ext-php-rs, SidecarModule, RustModuleDefinition, NativeModuleDefinition, SidecarManager)."
---

# Laravel Rust Bridge Extension Builder

Build fast, memory-safe, SOLID Rust extensions for Laravel 11–13 and PHP 8.2–8.6 without adding domain code to the bridge core (`src/` or `rust/sidecar/`).

## 1. Choose the transport first

Pick `ext-php-rs` or a Tokio sidecar before you write Rust code.

- **Use `ext-php-rs` (in-process native extension)** when the crate runs synchronous CPU work on bytes or strings and needs sub-millisecond FFI latency. Measured 2026-12-02 with `php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=2`: `35.51 ms` vs paired `146.23 ms` PHP GD (`4.12x`; `3.70x` vs `131.21 ms` Run A GD) with `+0.055 ms` FFI overhead.
- **Use a Tokio sidecar (`laravel_rust_bridge_sidecar`)** when the crate needs async I/O, Tokio, persistent connection pools, high concurrency, process isolation, or first-party `laravel-rust`. Measured 2026-12-02 with `NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php`: `100,000 × 1s` tasks finished in `1,079.3 ms` at `48.34 MB` RSS (`368 B/job`), and `200 × 100ms` HTTP requests used `8.8x` less PHP CPU than `curl_multi`.
- Never spawn a Tokio runtime inside an `ext-php-rs` function; move async crates to a Tokio sidecar instead.
- Never send multi-megabyte raw binary files inside JSON sidecar frames; process raw bytes in `ext-php-rs` or pass local file paths instead.

## 2. Keep domain code separate from bridge core

- Put pure Rust domain logic in its own library crate (`rust/core/`) with zero `ext-php-rs` or sidecar dependencies so `cargo test --release` and benchmarks run directly without PHP.
- Keep `src/` and `rust/sidecar/` free of domain logic. Register standalone extensions from their own `ServiceProvider` using `RustBridge::registerNativeModule()`, `RustBridge::registerSidecar()`, and `RustBridge::registerSidecarModule()`.
- Follow SOLID plugin boundaries: expose one typed PHP contract per module, use `final readonly` DTOs for inputs and outputs, and never add domain branches inside `BridgeManager`.

## 3. Build an optimized `ext-php-rs` extension

Read [references/ext-php-rs-optimization.md](references/ext-php-rs-optimization.md) before writing `ext-php-rs` Rust or PHP adapter code.

1. Export `<ext>_version()`, `<ext>_abi_version()`, and feature `#[php_function]` bindings in a thin `cdylib` crate.
2. Wrap every `#[php_function]` entry point in `std::panic::catch_unwind(AssertUnwindSafe(...))` so a panic never unwinds across the Zend Engine C ABI.
3. Accept binary inputs via `BinarySlice<'_, u8>` and return owned bytes via `Binary<u8>` to avoid UTF-8 validation and extra copies.
4. Validate byte size, dimensions, and count limits before decoding pixels or allocating large buffers in both PHP and Rust.
5. Register the module in `ServiceProvider::boot()` with `NativeModuleDefinition` and `NativeExtensionSpec::forExtension(...)`, plus a PHP fallback factory when `auto` mode applies.

## 4. Build an optimized Tokio sidecar module

Read [references/sidecar-optimization.md](references/sidecar-optimization.md) before writing a sidecar daemon or PHP sidecar client.

1. Embed the `laravel-rust-bridge-sidecar` library crate and implement the `SidecarModule` trait (`name()`, `actions()`, `handle()`).
2. Register modules on `ModuleRegistry` and call `serve_with_config(&config, registry).await` to inherit constant-time auth, fail-closed non-loopback TCP guards, atomic `0600` Unix sockets, bounded NDJSON frames, connection semaphores, and `system.health`.
3. Redact secrets as `[REDACTED]` in Rust `fmt::Debug` and PHP `__debugInfo()`.
4. Keep `laravel-rust` pinned to an exact verified version (`=0.1.4`, `default-features = false`) and install `SafeDnsResolver` plus `OutboundHttpPolicy` on any outbound HTTP client.
5. Register dedicated daemons via `RustBridge::registerSidecar('<name>', new SidecarEndpointConfig(...))` (never use `"default"`) and bind the PHP service via `SidecarModuleDefinition`.

## 5. Build and verify before shipping

Run each command and check its exit code (`0` = pass; non-zero = stop and fix):

```bash
# Format check
cargo fmt --all --check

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
php -d extension=./target/release/lib<ext>.dylib artisan rust-bridge:status --no-probe
```

When tests are requested or before a merge:
1. Run pure Rust unit tests: `cargo test --release -p <your-core-crate>`.
2. Run PHP feature tests both with and without `-d extension=...`, overriding extension probes via `RustBridge::overrideDetector('<ext>', ...)` to test `auto`, `native`, `php`, and ABI mismatch paths.
3. Benchmark both paths on identical fixtures and report mean wall time, p95 wall time, CPU time, and FFI delta against direct Rust.
