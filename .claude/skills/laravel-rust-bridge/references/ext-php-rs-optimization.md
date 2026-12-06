# `ext-php-rs` Extension Optimization & Safety Reference

Load this reference when building or optimizing an in-process PHP (`8.2–8.6`) native extension for `olgunozoktas/laravel-rust-bridge`.

## 1. Crate Split & Build Setup

Split every native feature into two crates:

- `rust/core/` (`lib`): pure Rust domain logic, `thiserror` error types, zero `ext-php-rs` imports.
- `rust/ext/` (`cdylib`): thin PHP binding calling `rust/core/`.

Add `build.rs` in `rust/ext/` for macOS `cdylib` linking and PHP version rebuild detection:

```rust
fn main() {
    println!("cargo::rerun-if-env-changed=CARGO_CFG_TARGET_OS");
    println!("cargo::rerun-if-env-changed=PHP");
    println!("cargo::rerun-if-env-changed=PHP_CONFIG");

    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("macos") {
        println!("cargo:rustc-cdylib-link-arg=-undefined");
        println!("cargo:rustc-cdylib-link-arg=dynamic_lookup");
    }
}
```

Match `ZEND_MODULE_API` between `PHP_CONFIG` used at compile time and the target PHP binary (`ext-php-rs 0.17.1` supports PHP `8.2` `20220829`, `8.3` `20230831`, `8.4` `20240924`, `8.5` `20250925`, and `8.6` `20260924`). Avoid PHP 8.3+ typed class constants in shared PHP adapters so packages support PHP `^8.2`.

## 2. Panic-Safe FFI & ABI Contract

Always export three functions with your extension prefix:

```rust
use ext_php_rs::binary::Binary;
use ext_php_rs::binary_slice::BinarySlice;
use ext_php_rs::prelude::*;
use std::panic::{AssertUnwindSafe, catch_unwind};

pub const ABI_VERSION: i64 = 1;

#[php_function]
pub fn my_ext_version() -> &'static str {
    env!("CARGO_PKG_VERSION")
}

#[php_function]
pub fn my_ext_abi_version() -> i64 {
    ABI_VERSION
}

#[php_function]
pub fn my_ext_process(input: BinarySlice<'_, u8>) -> PhpResult<Binary<u8>> {
    let result = catch_unwind(AssertUnwindSafe(|| my_core::process(input.as_ref())));
    match result {
        Ok(Ok(bytes)) => Ok(Binary::from(bytes)),
        Ok(Err(err)) => Err(PhpException::from_message(format!("INVALID_INPUT: {err}"))),
        Err(_) => Err(PhpException::from_message("PROCESSING_ERROR: rust panic".to_owned())),
    }
}
```

- Always use structured prefixes (`INVALID_INPUT:`, `PROCESSING_ERROR:`) so the PHP adapter maps them to typed exceptions cleanly.
- Bump `ABI_VERSION` whenever a function signature or return structure changes.

## 3. High-Impact Performance Patterns

Proven in `examples/image-variants` (measured 2026-12-02: `2.27x` speedup at `effort = 4`, `4.12x` speedup at `effort = 2`, `+55 µs` FFI overhead):

1. **Single-pass zero-copy decode:** Validate headers before decoding pixels, then take ownership (`into_rgb8()` / `into_rgba8()`) instead of cloning pixel buffers.
2. **One FFI call per batch:** Accept all target variants in one call so Rust decodes the source input once instead of once per variant.
3. **Bounded persistent worker pool (`OnceLock`):** Avoid spawning OS threads per FFI call (`pthread_create`/`pthread_join` overhead) and avoid unbounded Rayon pools under PHP-FPM where multiple PHP workers already run concurrently. Pair a small 2-worker pool with the calling thread for 3-way parallelism.
4. **Thread-local scratch buffer reuse (`thread_local!`):** Reuse intermediate resize/encode buffers across calls (with a capacity cap to prevent retaining one huge spike forever) to eliminate per-call `mmap` page faults.
5. **Direct output writers:** Write compressed bytes directly into a pre-sized Rust `Vec<u8>` instead of allocating C library scratch buffers and performing an extra `memcpy`.
6. **Adaptive encoder threading:** Enable internal C-library threads only for large outputs (e.g., `>= 600,000` pixels); keep small outputs single-threaded to avoid thread-wake latency.
7. **Cached PHP extension detection:** Pass `NativeExtensionDetector` from `NativeModuleDefinition`; it caches `extension_loaded`, required symbols, and ABI probes once per process.

## 4. Defense-in-Depth Input Guards

- Enforce byte size, max width/height, max total pixels, and max item count **before** decoding or allocating in both PHP (`InvalidArgumentException` / domain exception) and Rust.
- Forward custom Laravel config limits into Rust as an optional parameter so PHP and Rust enforce identical bounds without redundant header parsing in PHP.
- Reject NUL bytes, backslashes, and `..` path traversal segments in any Horizon job that reads or writes Storage paths.

## 5. Laravel Registration Pattern

```php
$bridge->registerNativeModule(new NativeModuleDefinition(
    name: 'my-module',
    extension: NativeExtensionSpec::forExtension(
        extensionName: 'my_ext',
        expectedAbiVersion: 1,
        requiredFunctions: ['my_ext_process'],
    ),
    nativeFactory: fn (Application $app, NativeExtensionDetector $detector) => new NativeMyService($detector),
    fallbackFactory: fn (Application $app) => new PhpMyService(),
    contract: MyServiceContract::class,
    mode: fn (Application $app) => BackendMode::fromConfig($app->make('config')->get('my_pkg.backend', 'auto')),
    package: 'vendor/laravel-rust-my-module',
));
```

In tests, never overwrite global singletons; isolate probes with `RustBridge::overrideDetector('my_ext', NativeExtensionDetector::fromSpec(...))`.
