# Integrating a New Rust Crate

> **Building a standalone third-party Composer package?**
> You do **not** need to fork `laravel-rust-bridge`. Follow [docs/building-a-third-party-package.md](building-a-third-party-package.md) and [docs/protocol-v1.md](protocol-v1.md).

Because `src/` and `rust/sidecar/` are strictly pure bridge core, every domain crate lives as a standalone extension (either in your own repository or under `examples/<your-module>/` inside this workspace).

Choose the execution model that fits your crate:

- **In-process native extension (`ext-php-rs`)**: Use this for synchronous, CPU-bound work on in-memory bytes or structured data. Reference template: `examples/image-variants/`.
- **Long-lived Tokio sidecar (`laravel_rust_bridge_sidecar`)**: Use this for async I/O, persistent connection pools, or first-party `laravel-rust` crates. Reference templates: `examples/laravel-http/` and `examples/async-fanout/`.

---

## Path A: Adding a Standalone Native Extension (`ext-php-rs`)

Copy `examples/image-variants/` as your blueprint:

1. **Pure-Rust domain crate (`examples/<feature>/rust/core/`)**
   - Wrap the upstream Rust crate behind a pure-Rust API with typed input/output structs and `thiserror` errors.
   - Keep this crate free of `ext-php-rs` so you can unit-test and benchmark it directly.
2. **Thin `ext-php-rs` binding crate (`examples/<feature>/rust/ext/`)**
   - Export `<ext>_version()`, `<ext>_abi_version()`, and your feature `#[php_function]` entry points.
   - Wrap every FFI call in `std::panic::catch_unwind`.
   - Declare `crate-type = ["cdylib"]` and add `build.rs` with `-undefined dynamic_lookup` on macOS.
3. **PHP contract, adapters, and ServiceProvider (`examples/<feature>/src/`)**
   - Define your typed PHP interface (`Contracts/...`), native adapter (`Native/...`), and optional PHP fallback (`Php/...`).
   - Write a Laravel `ServiceProvider` that calls `RustBridge::registerNativeModule(new NativeModuleDefinition(...))` in `boot()`.
4. **Tests**
   - Test `auto`, `native`, and `php` modes using `RustBridge::overrideDetector(...)`, invalid input guards, and native extension execution.

---

## Path B: Adding a Standalone Tokio Sidecar Extension

Copy `examples/laravel-http/` or `examples/async-fanout/` as your blueprint:

1. **Pure-Rust async crate (`examples/<feature>/rust/core/`)**
   - Implement your async logic with `serde::{Deserialize, Serialize}` DTOs and `#[tokio::test]` tests.
2. **Standalone sidecar binary (`examples/<feature>/rust/sidecar/`)**
   - Depend on `laravel-rust-bridge-sidecar` (the pure library in `rust/sidecar/`).
   - Implement `SidecarModule` (`name()`, `actions()`, `handle(...)`) in `src/module.rs`.
   - Register it in `src/main.rs` and call `serve_with_config(&config, registry).await`.
   - Your binary automatically inherits constant-time auth, fail-closed non-loopback TCP protection, atomic `0600` Unix sockets, bounded frame reads, connection limits, idle timeout, and `system.health`.
3. **PHP contract, DTOs, client, and ServiceProvider (`examples/<feature>/src/`)**
   - Inject `SidecarTransportInterface` into your PHP client and call `$this->transport->call('<module>', '<action>', [...])`.
   - Register the sidecar endpoint (or use `'default'`) and register the module via `RustBridge::registerSidecarModule(new SidecarModuleDefinition(...))` in `boot()`.
4. **Tests**
   - Spawn the compiled sidecar binary on `tcp://127.0.0.1:0` and verify end-to-end typed RPC responses and error paths.
