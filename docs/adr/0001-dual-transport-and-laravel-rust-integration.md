# ADR 0001: Dual-Transport Rust Integration and First-Party Laravel Rust Selection

- **Date:** 2026-12-02
- **Status:** Accepted
- **Target runtime:** Laravel 13 (`^13.0`), PHP 8.4 (`^8.4`), Rust `>= 1.99` (Edition 2024)

## Context

Laravel 13 applications often need Rust for two distinct workloads without rewriting the application in Rust:

1. **CPU-bound synchronous transforms** (such as decoding a screenshot once and producing multiple WebP variants in a Horizon job), where serialization and IPC latency would erode the gain if run out of process.
2. **Async I/O workloads that require a long-lived Tokio runtime and connection pools** (such as concurrent outbound HTTP requests through Laravel for Rust's HTTP client), where spinning up a Tokio runtime per PHP request inside an `ext-php-rs` call would waste threads, lose TCP/TLS pool reuse, and risk FFI/signal conflicts inside PHP-FPM workers.

## Findings from Inspecting Laravel Rust (`0.1.4`)

Before writing any adapter, we inspected `https://crates.io/crates/laravel-rust`, `https://crates.io/search?q=laravel`, and the `https://github.com/laravel/rust-framework` source tree (`0.1.4`):

- **First-party workspace crates:** `laravel/rust-framework` publishes `laravel-rust = "0.1.4"` together with internal workspace crates (`laravel-rust-client`, `laravel-rust-core`, `laravel-rust-http`, `laravel-rust-cache`, `laravel-rust-database`, `laravel-rust-queue`, `laravel-rust-events`, `laravel-rust-notifications`, `laravel-rust-schedule`, `laravel-rust-workflow`, `laravel-rust-feature`, `laravel-rust-console`, `laravel-rust-redis`, `laravel-rust-reverb`, `laravel-rust-search`, plus procedural macro crates). Every internal crate declares `[lib] name = "laravel"` and states: *"Internal crate of Laravel for Rust ... Depend on `laravel-rust` instead"*.
- **Runtime requirements of `laravel-rust-client = "0.1.4"`:**
  - `crates/client/src/http/client/service.rs` (`open()`) requires an active `laravel::context::Context` Tokio task-local (`Context::expect_for("laravel::http::client", caller)`).
  - `open()` reads `context.config().app.base_path`, `context.part::<Fakes>()`, and `context.services().built::<Client>()`.
  - `reqwest` (`0.13`) is compiled with `rustls-no-provider`; constructing a `reqwest::Client` panics unless `rustls::crypto::ring::default_provider().install_default()` has been called, even for plain HTTP URLs.
  - All helpers for assembling a bare `Context` without `Application` (`context::Internals`, `http::client::Fakes`, `tls::install_crypto_provider`) are marked `#[doc(hidden)]` inside `laravel-rust-core`.
- **Compiler floor:** `laravel-rust = "0.1.4"` sets `rust-version = "1.99"` and `edition = "2024"`.

## Decision

1. **Support two transports inside one Composer package behind typed PHP interfaces:**
   - **In-process native extension (`rust/ext`, `ext-php-rs = "0.16.5"`):** Used for CPU-bound synchronous work (`ImageVariantGenerator`). Pure Rust processing lives in `rust/core/image-variants` with zero PHP dependencies. A pure PHP fallback (`GdImageVariantGenerator`) implements the identical contract so `auto` mode works even when the extension is absent or ABI-incompatible.
   - **Long-lived Tokio sidecar (`rust/sidecar`):** Used for async Rust crates that rely on a persistent Tokio runtime (`ConcurrentHttpClient`). PHP communicates over persistent NDJSON streams (`tcp://` or `unix://`) via a shared `SidecarTransport` and Rust `ModuleRegistry`.

2. **Pin the first-party facade crate `laravel-rust = { version = "=0.1.4", default-features = false }`:**
   - Disabling default features omits `inertia` and `minijinja` and avoids optional database, Redis, S3, SQS, SES, Reverb, Search, and OpenTelemetry stacks.
   - `laravel-rust = "=0.1.4"` re-exports `laravel-rust-client = "=0.1.4"` under its supported public API (`laravel::http::client`, `laravel::stream::StreamExt`, `laravel::Application::configure`, `laravel::config::Env`).
   - `LaravelHttpBridge::new()` creates one isolated `Application` with `Env::default()` (no host `.env` file reads), installs the `rustls` `ring` provider automatically, and registers a shared connection-pooled `Client`.
   - `LaravelHttpBridge::send_batch()` enters `app.scope(async move || { ... })` and dispatches requests concurrently with `laravel::stream::iter(...).map(...).buffered(max_concurrency).collect().await`.

3. **Keep image processing independent of PHP bindings and comparable to PHP GD:**
   - `rust/core/image-variants` uses `image = "0.25.10"` (single decode to RGBA8), `fast_image_resize = "6.2.0"` (SIMD Catmull-Rom resampling), and `webp = { version = "0.3.1", default-features = false }` (`libwebp` lossy encoding at quality 1–100, matching PHP GD's `imagewebp(..., $quality)`).
   - Both PHP and Rust compute target height with `round((source_height * target_width) / source_width)` clamped to `>= 1` so output dimensions match pixel-for-pixel.
   - Binary payloads cross `ext-php-rs` via `BinarySlice<'_, u8>` (zero-copy input) and `Binary<u8>` (NUL-safe output).

4. **Explicitly defer framework-coupled concerns:**
   - ORM/Eloquent interoperability, authentication/guards, session storage sharing, and consuming serialized PHP queue payloads from Rust workers are out of scope for v0.1.0.

## Consequences

- **Positive:** Laravel developers resolve typed interfaces (`ImageVariantGenerator`, `ConcurrentHttpClient`) from the service container without handling FFI or socket framing. Adding a third crate requires only a Rust core crate, a thin binding or sidecar match arm, and a PHP interface/adapter.
- **Positive:** Avoiding `#[doc(hidden)]` internals of `laravel-rust-client` keeps the integration compatible with Laravel for Rust's documented public API.
- **Trade-off:** Compiling the sidecar depends on Rust `>= 1.99` (required by `laravel-rust = 0.1.4`) and compiles the non-optional core subcrates of `laravel-rust`.
- **Trade-off:** Operators deploy the native extension (`.so` / `.dylib`) and/or sidecar binary separately from `composer install`, with explicit ABI version checks (`laravel_rust_bridge_abi_version()`) protecting against drift.
