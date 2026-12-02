# Change Note: Initial Laravel 13 + Rust Integration Package (v0.1.0)

- **Date:** 2026-12-02 21:08
- **Area:** back-end
- **Agent:** gemini

## What Changed

Created the isolated open-source Composer and Cargo workspace `olgunozoktas/laravel-rust-bridge` (`v0.1.0`):

1. **First-party Laravel Rust HTTP adapter (`rust/core/laravel-http`, `rust/sidecar`, `src/Sidecar/`):**
   - Pins `laravel-rust = { version = "=0.1.4", default-features = false }` (re-exporting `laravel-rust-client = "=0.1.4"`).
   - Runs a long-lived Tokio sidecar daemon (`laravel-rust-bridge-sidecar`) speaking NDJSON over TCP or Unix domain sockets via the shared `SidecarTransport` and Rust `ModuleRegistry`.
   - Exposes `Olgun\RustBridge\Contracts\ConcurrentHttpClient` via Laravel DI.

2. **Native PHP 8.4 performance module (`rust/core/image-variants`, `rust/ext`, `src/Native/`, `src/Php/`):**
   - Pure Rust crate `bridge-image-variants` decodes screenshots once (`image 0.25.10`) and generates `[768, 960, 1536]` lossy WebP variants (`fast_image_resize 6.2.0` + `webp 0.3.1`).
   - Thin `ext-php-rs 0.16.5` extension (`laravel_rust_bridge`) exports `laravel_rust_bridge_version()`, `laravel_rust_bridge_abi_version()`, and `laravel_rust_bridge_generate_webp_variants(...)`.
   - `GdImageVariantGenerator` provides a pure PHP fallback with identical dimensions and comparable quality settings.
   - Configurable `auto`, `native`, and `php` backend modes in `config/rust_bridge.php` plus Horizon-compatible `GenerateScreenshotVariantsJob`.

3. **Verification, Example App, Benchmarks, and Documentation:**
   - Real Laravel `13.45.0` example app in `example-app/` verifying Composer auto-discovery, DI, Horizon job, fallback, native calls, and sidecar end-to-end tests.
   - Runnable three-tier benchmark (`benchmarks/run_all.php`, `rust/bench`) and saved results (`docs/benchmarks.md`).
   - ADR (`docs/adr/0001-dual-transport-and-laravel-rust-integration.md`), build guide (`docs/building-the-extension.md`), third-crate guide (`docs/adding-a-crate.md`), and ecosystem audit (`docs/laravel-rust-ecosystem-audit.md`).

## Commands to Run

- Build release extension, sidecar, and bench binary (macOS):
  `PHP=/opt/homebrew/bin/php PHP_CONFIG=/opt/homebrew/bin/php-config LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib cargo +1.99.1-aarch64-apple-darwin build --release`
- Run Rust core tests:
  `NO_PROXY=127.0.0.1,localhost cargo +1.99.1-aarch64-apple-darwin test --release -p bridge-image-variants -p bridge-laravel-http`
- Run package and example-app Pest tests:
  `NO_PROXY=127.0.0.1,localhost php -d extension=./target/release/liblaravel_rust_bridge.dylib vendor/bin/pest`
- Run three-tier benchmark:
  `php benchmarks/run_all.php --iterations=30 --warmup=5`

## What It Must Never Do

- Never read `.env` files inside the Rust sidecar (always initialize `laravel::Application` with `Env::default()`).
- Never couple `bridge-image-variants` to `ext-php-rs` or PHP headers.
- Never silently swallow missing-extension or ABI mismatch errors when `rust_bridge.native.backend` is `native`.
