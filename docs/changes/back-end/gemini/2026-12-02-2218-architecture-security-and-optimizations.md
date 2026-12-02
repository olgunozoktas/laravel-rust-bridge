# Change Note: Architecture Refactor, Security Hardening, and Low-Level Optimizations

- **Date:** 2026-12-02 22:18
- **Area:** back-end
- **Agent:** gemini

## What Changed

1. **Security hardening (Rust + PHP):**
   - Added `ImageLimits` (`rust/core/image-variants/src/limits.rs`) and `ImageInputValidator` (`src/Support/ImageInputValidator.php`) to block decompression bombs via header-first dimension and megapixel checks before full decoding.
   - Added `OutboundHttpPolicy` (`rust/core/laravel-http/src/policy.rs`) enforcing `http`/`https` schemes, header CR/LF/NUL rejection, DNS-resolved private/loopback/metadata SSRF blocking (`--block-private-networks`), host allowlisting (`--allowed-hosts`), disabled redirects under SSRF policy, and 8 MiB response body caps.
   - Hardened `rust/sidecar` with constant-time shared-secret authentication (`src/auth.rs`, `--auth-token-env`), bounded frame allocation (`AsyncReadExt::take`), active connection semaphore (`--max-connections`), idle timeouts (`--idle-timeout-ms`), and `0600` Unix socket permissions.
   - Added path-traversal protection (`..`, `\0`, `\`) in `GenerateScreenshotVariantsJob`.

2. **Design patterns & Laravel DX:**
   - Refactored `rust/sidecar` to a plugin `SidecarModule` trait (`src/module.rs`, `src/modules/*.rs`) with dynamic `ModuleRegistry` discovery.
   - Added `SidecarTransportInterface`, `CircuitBreakerTransport` decorator, `BridgeManager`, `RustBridge` facade, `NativeFallbackTriggered` event, `BridgeDiagnostics` DTO, and `php artisan rust-bridge:status`.

3. **Further performance optimizations:**
   - Replaced per-call `thread::scope` spawns in `bridge-image-variants` with a bounded persistent 2-worker pool (`src/pool.rs`) keeping `thread_local! Resizer` scratch buffers warm across calls.
   - Replaced `WebPMemoryWriter` with a custom zero-copy `vec_webp_writer` callback writing directly into a pre-sized `Vec<u8>`.
   - Removed per-call CSPRNG syscalls and unnecessary `substr()` copies from `SidecarTransport`.

## Commands to Run

- Build release workspace: `PHP=/opt/homebrew/bin/php PHP_CONFIG=/opt/homebrew/bin/php-config LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib cargo +1.99.1-aarch64-apple-darwin build --release --offline`
- Inspect status in Laravel: `cd example-app && php artisan rust-bridge:status --no-probe`

## What It Must Never Do

- Never place `auth_token` or secrets into `RustBridgeException::context()` or process CLI flags (always pass via `--auth-token-env`).
- Never decode untrusted image bytes before header dimensions pass `ImageLimits` / `ImageInputValidator`.
- Never trip `CircuitBreakerTransport` on application-level RPC errors (`isTransportFailure() === false`).
