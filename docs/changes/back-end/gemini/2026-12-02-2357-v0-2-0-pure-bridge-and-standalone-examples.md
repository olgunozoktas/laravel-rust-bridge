# 2026-12-02 — Pure Bridge Core & Standalone Example Extensions (`v0.2.0`)

## Summary
- Separated all domain modules (`image-variants`, `laravel-http`, `async-fanout`) out of `src/` and `rust/sidecar/` into standalone Rust + Laravel extensions under `examples/`.
- Kept `src/`, `config/rust_bridge.php`, and `rust/sidecar/` (`laravel_rust_bridge_sidecar`) strictly as the reusable Laravel ↔ Rust bridge core.
- Renamed the native image extension crate to `laravel-rust-image-variants-ext` (`liblaravel_rust_image_variants.{so,dylib}`), and split the sidecars into `laravel-rust-http-sidecar` and `laravel-rust-async-fanout-sidecar`.
- Added `ImageVariantsServiceProvider`, `LaravelHttpServiceProvider`, and `AsyncFanoutServiceProvider` using the SOLID plugin SDK (`RustModuleDefinition`, `NativeModuleDefinition`, `SidecarModuleDefinition`, `BridgeContext`, `NativeExtensionRegistry`, `SidecarManager`).
- Added `BridgeManager::overrideDetector()` for per-extension test injection without global singleton collisions.
- Updated `example-app/`, `benchmarks/`, `tests/`, `README.md`, `CHANGELOG.md`, `AGENTS.md`, and docs.

## Design Patterns Used
- **Open/Closed Polymorphic Plugin (`RustModuleDefinition`)**: `BridgeManager` coordinates modules without domain-specific methods or switch branches.
- **Mediator (`BridgeContext`)**: passes registries and sidecar managers to plugins without circular references.
- **Flyweight + Observer (`NativeExtensionRegistry`)**: caches extension probes per `NativeExtensionSpec` and dispatches `NativeFallbackTriggered` once per extension.
- **Factory + Decorator (`SidecarManager` + `CircuitBreakerTransport`)**: constructs named sidecar connections and layers circuit breaking cleanly.
