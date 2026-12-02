# Integrating a Third Rust Crate

> **Building a separate third-party Composer package instead of editing this repository?**
> You do **not** need to fork `laravel-rust-bridge`. Use the third-party plugin SDK (`RustBridge::registerNativeModule()`, `RustBridge::registerSidecar()`, `RustBridge::registerSidecarModule()`, and the reusable `laravel_rust_bridge_sidecar` Rust library). See [docs/building-a-third-party-package.md](building-a-third-party-package.md) and [docs/protocol-v1.md](protocol-v1.md).

This guide covers adding a crate directly inside this workspace. This package separates domain logic, transport/FFI wiring, and Laravel contracts so you can add a new Rust crate with minimal boilerplate.

First, decide which execution model fits the crate:

- **In-process native extension (`ext-php-rs`)**: Choose this for synchronous, CPU-bound work on in-memory bytes or structured data (image transforms, compression, hashing, parsing, HTML sanitization).
- **Long-lived Tokio sidecar (`laravel-rust-bridge-sidecar`)**: Choose this for async I/O crates, persistent connection pools, HTTP/gRPC clients, or first-party `laravel-rust` modules that require a Tokio runtime.

---

## Path A: Adding an In-Process Native Crate (`ext-php-rs`)

Suppose you want to integrate a Rust HTML sanitizer or PDF/CSV parser crate (`my-crate`).

### Files to add or change

1. **`Cargo.toml` (workspace root)**
   - Add `"rust/core/my-feature"` to `[workspace].members`.
   - Declare `my-crate` and `bridge-my-feature = { path = "rust/core/my-feature" }` under `[workspace.dependencies]`.
2. **`rust/core/my-feature/Cargo.toml` and `rust/core/my-feature/src/lib.rs`**
   - Wrap `my-crate` behind a pure Rust API with typed input/output structs and `thiserror` errors.
   - Keep this crate free of `ext-php-rs` so it can be unit-tested and benchmarked directly.
3. **`rust/ext/Cargo.toml` and `rust/ext/src/lib.rs`**
   - Depend on `bridge-my-feature.workspace = true`.
   - Add a thin `#[php_function]` adapter (use `BinarySlice<'_, u8>` / `Binary<u8>` for binary payloads).
   - Register it in `get_module(...)` with `.function(wrap_function!(...))`.
   - Bump `ABI_VERSION` if you change existing function signatures (additive functions can keep or bump `ABI_VERSION` together with `config/rust_bridge.php`).
4. **PHP contract, value objects, and adapters (`src/`)**
   - `src/Contracts/MyFeature.php`: typed interface exposed to Laravel apps.
   - `src/Native/NativeMyFeature.php`: calls the `ext-php-rs` function through `NativeExtensionDetector`.
   - `src/Php/PhpMyFeature.php` (optional fallback): pure PHP implementation for `auto` mode.
5. **`src/RustBridgeServiceProvider.php`**
   - Bind `MyFeature::class` using `BackendMode::fromConfig(...)` and the shared `NativeExtensionDetector`.
6. **`tests/Feature/MyFeatureTest.php`**
   - Test both fallback and native paths, invalid input errors, and container resolution.

---

## Path B: Adding an Out-of-Process Async Crate (Tokio Sidecar)

Suppose you want to integrate an async crate (for example, another `laravel-rust` module or an async search/webhook client).

### Files to add or change

1. **`Cargo.toml` (workspace root)**
   - Add `"rust/core/my-async-feature"` to `[workspace].members`.
   - Declare the upstream crate and `bridge-my-async-feature` under `[workspace.dependencies]`.
2. **`rust/core/my-async-feature/Cargo.toml` and `rust/core/my-async-feature/src/lib.rs`**
   - Write the async Rust adapter with `serde::{Deserialize, Serialize}` request/response DTOs and `#[tokio::test]` tests.
3. **`rust/sidecar/Cargo.toml`, `rust/sidecar/src/modules/my_async_feature.rs`, and `rust/sidecar/src/main.rs`**
   - Depend on `bridge-my-async-feature.workspace = true`.
   - Implement the `SidecarModule` trait (`name()`, `actions()`, `handle(...)`) in `rust/sidecar/src/modules/my_async_feature.rs` and export it from `rust/sidecar/src/modules/mod.rs`.
   - Register it in `rust/sidecar/src/main.rs` with `.register(MyAsyncFeatureModule::new(...))`. `system.health` automatically advertises the new module and its actions.
4. **PHP contract, DTOs, and sidecar client (`src/`)**
   - `src/Contracts/MyAsyncFeature.php`: typed PHP interface.
   - `src/Data/...`: readonly request/response value objects.
   - `src/Sidecar/RustMyAsyncFeature.php`: inject `SidecarTransportInterface` (gains auth token + optional circuit breaker automatically) and call `$this->transport->call('my-async-feature', 'run', [...])`.
5. **`src/RustBridgeServiceProvider.php` and `src/BridgeManager.php`**
   - Bind `MyAsyncFeature::class` to `RustMyAsyncFeature` using `SidecarTransportInterface::class`.
   - Optionally expose a convenience accessor on `BridgeManager` (and `RustBridge` facade).
6. **`tests/Feature/MyAsyncFeatureTest.php`**
   - Verify end-to-end RPC execution against the compiled sidecar binary.
