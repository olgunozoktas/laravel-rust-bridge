# Laravel Rust Bridge — Project Agent Rules

One source per project. `CLAUDE.md` and `GEMINI.md` import this file. This file holds rules and reference links only.

## Reference Documents

- Documentation hub and reading order: [docs/README.md](docs/README.md)
- Comparing `ext-php-rs` native extensions vs Tokio sidecar modules: [docs/ext-php-rs-vs-sidecar.md](docs/ext-php-rs-vs-sidecar.md)
- Architecture, SOLID patterns, and security controls: [docs/architecture-and-security.md](docs/architecture-and-security.md)
- Dual-transport and `laravel-rust` crate ADR: [docs/adr/0001-dual-transport-and-laravel-rust-integration.md](docs/adr/0001-dual-transport-and-laravel-rust-integration.md)
- Building and installing the native extension and sidecar: [docs/building-the-extension.md](docs/building-the-extension.md)
- Integrating a crate inside this workspace: [docs/adding-a-crate.md](docs/adding-a-crate.md)
- Building a third-party Laravel + Rust package without forking: [docs/building-a-third-party-package.md](docs/building-a-third-party-package.md)
- Sidecar NDJSON RPC Wire Protocol v1: [docs/protocol-v1.md](docs/protocol-v1.md)
- Laravel Rust crate ecosystem audit: [docs/laravel-rust-ecosystem-audit.md](docs/laravel-rust-ecosystem-audit.md)
- Benchmark methodology and measurements: [docs/benchmarks.md](docs/benchmarks.md)
- Project extension-builder skill: [.claude/skills/laravel-rust-bridge/SKILL.md](.claude/skills/laravel-rust-bridge/SKILL.md)
- Session context snapshots: `docs/context/` (read newest first; never overwrite older files)
- Dated change notes: `docs/changes/` (record changes there, never in this file)

## Rules

### 1. Always follow the `design-patterns` skill (2026-12-02)
- Load the `design-patterns` skill before writing or refactoring PHP or Rust abstractions.
- Answer its four questions before adding classes or interfaces; use a pattern only for a current problem.
- Prefer Laravel-native patterns first (Service Container, Manager, Facade, Events, Middleware).
- Keep `BridgeManager` Open/Closed: add new modules and transports by implementing `RustModuleDefinition`, not by adding `if`/`switch` branches inside `BridgeManager`.
- Name the pattern used in a brief class comment or the PR description.

### 2. Always follow our Rust skills (2026-12-02)
- Load the `rust-development` skill before writing or editing any `.rs` file or `Cargo.toml` (and `rust-gpui` if GPUI work is ever added).
- Keep `src/` and `rust/sidecar/` strictly free of domain modules (image processing, HTTP batching, async fanout belong in `examples/` or third-party packages).
- Keep pure-Rust domain crates (`examples/*/rust/core`) free of `ext-php-rs` and PHP bindings.
- Wrap every `ext-php-rs` FFI entry point in `std::panic::catch_unwind` so Rust panics never unwind across the Zend Engine C ABI.
- Keep `laravel-rust` pinned to an exact verified version (`=0.1.4`, `default-features = false`) and use documented public APIs only.
- Enforce `ImageLimits` before decoding pixels, `OutboundHttpPolicy` + `SafeDnsResolver` on outbound HTTP, and bounded frame reads + constant-time auth on sidecar connections.
- Run `cargo fmt --all --check` before every commit that touches Rust code.

### 3. Keep this public repository clean (2026-12-02)
- Never commit `.env` files, hardcoded `base64:` `APP_KEY` values, secrets, logs, database dumps, or local machine paths.
- Keep `examples/laravel-app/.env.example` and `examples/laravel-app/config/app.php` free of hardcoded `base64:` keys.
- Redact secrets as `[REDACTED]` in both Rust `fmt::Debug` and PHP `__debugInfo()`.

### 4. Commands in order
- Build all reference Rust extensions and sidecars: `cargo build --release -p laravel-rust-image-variants-ext -p laravel-rust-http-sidecar -p laravel-rust-async-fanout-sidecar`
- Format Rust workspace: `cargo fmt --all`
- Lint PHP files: `php -l <file>`
- Inspect runtime bridge status: `php examples/laravel-app/artisan rust-bridge:status --no-probe`
- Run package tests (only when requested or at merge): `php -d extension=./target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest <explicit test paths>`
- Run Rust unit tests (only when requested or at merge): `cargo test --release -p <crate>`
