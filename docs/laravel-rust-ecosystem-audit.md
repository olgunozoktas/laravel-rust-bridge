# Laravel Rust Ecosystem and Source Audit

- **Audit date:** 2026-12-02
- **Sources inspected:**
  - `https://crates.io/crates/laravel-rust`
  - `https://crates.io/search?q=laravel` (API queries `q=laravel` and `q=laravel-rust`)
  - `https://github.com/laravel/rust-framework` (`Cargo.toml`, `src/lib.rs`, `src/foundation/mod.rs`, `crates/client/`, `crates/core/`, `docs/http-client.md`)

## 1. Official First-Party Crates (`github.com/laravel/rust-framework`)

All official crates published from `laravel/rust-framework` share version `0.1.4`, Edition `2024`, and `rust-version = "1.99"`:

| Crate | Version | Role | Notes |
| --- | --- | --- | --- |
| `laravel-rust` | `0.1.4` | Public framework facade (`lib` name: `laravel`) | Re-exports all internal crates; `default = ["inertia", "minijinja"]`; optional features: `database-*`, `redis`, `s3`, `sqs`, `ses`, `reverb`, `search`, `opentelemetry` |
| `laravel-rust-client` | `0.1.4` | Internal HTTP client (`lib` name: `laravel`) | Wraps `reqwest 0.13` (`rustls-no-provider`), `tokio`, `rustls` (`ring`). Package description: *"Depend on `laravel-rust` instead"* |
| `laravel-rust-core` | `0.1.4` | Internal errors, context, container, config, `stream`, `task` | Marked internal; `Context::new`, `Internals`, `TypeMap`, and `tls::install_crypto_provider` are `#[doc(hidden)]` |
| `laravel-rust-cache` | `0.1.4` | Cache, atomic locks, rate limiting | Internal |
| `laravel-rust-http` | `0.1.4` | Axum routing, requests, responses, validation, sessions, auth, storage | Internal |
| `laravel-rust-database` | `0.1.4` | SQLx connections, query builder, models, pagination | Internal |
| `laravel-rust-queue` | `0.1.4` | Jobs, drivers, workers, batches, chains | Internal |
| `laravel-rust-events` | `0.1.4` | Events and broadcasting | Internal |
| `laravel-rust-notifications` | `0.1.4` | Mail, notifications, SMS, Slack | Internal |
| `laravel-rust-schedule` | `0.1.4` | Scheduler and processes | Internal |
| `laravel-rust-workflow` | `0.1.4` | Durable workflows | Internal |
| `laravel-rust-feature` | `0.1.4` | Feature flags | Internal |
| `laravel-rust-console` | `0.1.4` | Console commands, prompts, signals | Internal |
| `laravel-rust-redis` | `0.1.4` | Named Redis connections, pipelines, pub/sub | Internal |
| `laravel-rust-reverb` | `0.1.4` | Local Reverb WebSocket server | Internal |
| `laravel-rust-search` | `0.1.4` | Full-text search over models | Internal |
| `laravel-rust-*macros` | `0.1.4` | Procedural macro crates (`core`, `database`, `model`, `http`, `validation`, `queue`, `macro-support`) | Re-exported by `laravel-rust` |

## 2. Notable Community Crates Found on `crates.io` (`q=laravel`)

The crates.io ecosystem around Laravel for Rust also contains community crates (not published by `laravel/rust-framework`), including:

- Wire-compatible utilities: `laravel-rust-encryption` (`0.1.0`, Encrypter port compatible with Laravel 10–13), `php-dates` (`0.2.0`), `laravel-hashids` (`0.2.0`)
- Ports of popular Laravel packages: `spatie-laravel-query-builder` (`0.1.0`), `spatie-laravel-translatable` (`0.1.2`), `laravel-sanctum` (`0.1.0`), `laravel-fortify` (`0.2.2`), `laravel-cashier` (`0.2.2`), `laravel-horizon` (`0.1.2`), `laravel-telescope` (`0.1.3`), `laravel-medialibrary` (`0.2.1`), `laravel-excel` (`0.2.1`), `laravel-openapi` (`0.1.1`)
- Domain/provider adapters: `laravel-rust-i18n` (`0.5.0`), `laravel-iam` (`1.4.0`), `laravel-rust-event-sourcing` (`0.2.1`), `laravel-rust-admin` (`0.1.1`), `laravel-rust-email-validator` (`0.1.1`), `laravel-qrcode` (`0.1.1`), `laravel-purifier` (`0.1.1`)

## 3. Verified Public API Used by This Package

This release pins `laravel-rust = { version = "=0.1.4", default-features = false }` (which pulls and re-exports `laravel-rust-client = "=0.1.4"`) and uses only documented public APIs:

- `laravel::Application::configure().replace_env(laravel::config::Env::default()).with_services(...).create()`
- `laravel::Application::scope(async move || { ... })`
- `laravel::http::Method`
- `laravel::http::client::{Client, Error, request}`
- `laravel::http::client::PendingRequest::{header, body, timeout, send}`
- `laravel::http::client::Response::{status, headers, url, text}`
- `laravel::stream::{self, StreamExt}` (`.buffered(max_concurrency)`)
- `laravel::VERSION`
