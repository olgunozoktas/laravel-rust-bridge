# Architecture, Design Patterns, and Security

This document describes the design patterns, performance architecture, and defense-in-depth security controls built into `olgunozoktas/laravel-rust-bridge`.

---

## 1. Design Patterns

Every abstraction exists to solve a concrete integration need across multiple Rust crates:

| Pattern | Location | Purpose |
| --- | --- | --- |
| **Ports & Adapters (Dependency Inversion)** | `src/Contracts/ImageVariantGenerator.php`, `ConcurrentHttpClient.php`, `ConcurrentTaskRunner.php`, `SidecarTransportInterface.php` | Laravel controllers and Horizon jobs depend only on typed interfaces; transport and FFI details stay isolated behind adapters. |
| **Strategy** | `NativeImageVariantGenerator` vs `GdImageVariantGenerator` | Interchangeable runtime implementations selected by `BackendMode` (`auto`, `native`, `php`) with identical dimensions and comparable quality settings. |
| **Laravel Manager + Facade** | `src/BridgeManager.php`, `src/Facades/RustBridge.php` | Central resolution for `images(?string $driver)`, `http()`, `tasks()`, `diagnostics()`, and custom driver registration via `extendImageDriver()`. |
| **Plugin Registry (Command/Handler)** | `rust/sidecar/src/module.rs`, `rust/sidecar/src/protocol.rs`, `rust/sidecar/src/modules/*.rs` | Dynamic `BTreeMap<&'static str, Arc<dyn SidecarModule>>`. `system.health` derives its module and action inventory directly from the registry. |
| **Decorator (Circuit Breaker)** | `src/Support/CircuitBreakerTransport.php` | Wraps `SidecarTransportInterface` to fail fast during sidecar outages without tripping on application-level RPC errors (`INVALID_INPUT`, `UNAUTHORIZED`). |
| **Observer (Domain Event)** | `src/Events/NativeFallbackTriggered.php` | Dispatched once per process when `auto` mode degrades to PHP GD so monitoring alerts on missing or ABI-mismatched extensions. |
| **Single-Responsibility Validator** | `src/Support/ImageInputValidator.php`, `rust/core/image-variants/src/limits.rs` | Enforces identical size, width, quality, effort, and decompression-bomb limits across both PHP and Rust backends. |
| **Immutable Value Objects** | `src/Data/*` (`final readonly class`) | Type-safe DTOs across FFI and RPC boundaries with zero mutable shared state. |

---

## 2. Performance Architecture

- **Persistent bounded worker pool (`rust/core/image-variants/src/pool.rs`):** A lazily initialized 2-worker pool (`OnceLock`) pairs with the calling thread to run `[768, 960, 1536]` in parallel with zero per-call `pthread_create`/`pthread_join` overhead and warm `thread_local!` `fast_image_resize::Resizer` scratch buffers.
- **Zero-copy libwebp output writer (`vec_webp_writer`):** Custom `WebPWriterFunction` appends compressed WebP chunks directly into a pre-sized Rust `Vec<u8>`, eliminating `WebPMemoryWriter` C reallocations and a second `memcpy`.
- **Direct YUV420 lossy import (`use_argb = 0`) + `thread_level = 1`:** Avoids an extra ARGB copy/conversion pass and enables libwebp internal macroblock threading.
- **Cached extension probe (`NativeExtensionDetector`):** Inspects `extension_loaded`, required symbols, and ABI version once per detector instance instead of six probes per call.
- **Low-allocation RPC framing (`SidecarTransport`):** Uses sequential per-connection frame IDs (avoiding per-call CSPRNG syscalls) and single-pass socket writes without unnecessary `substr()` copies.

---

## 3. Defense-in-Depth Security Controls

### Image Decompression-Bomb & Resource Limits

- **Rust (`ImageLimits`):** Rejects payloads over `32 MiB`, requests over `16` variants, dimensions over `16,384 × 16,384`, and pixel counts over `40 MP` by reading image headers via `ImageReader::into_dimensions()` **before** allocating pixel buffers. Also passes explicit `image::Limits` (`max_alloc`) to the decoder codec.
- **PHP (`ImageInputValidator`):** Runs `getimagesizefromstring()` before `imagecreatefromstring()` so the pure PHP GD fallback enforces identical megapixel and byte caps.
- **Job Path Safety (`GenerateScreenshotVariantsJob`):** Rejects NUL bytes, backslashes, and parent-directory traversal (`..`) segments in `sourcePath` and `outputDirectory`.

### Outbound HTTP SSRF & Header-Injection Guards (`OutboundHttpPolicy`)

- **Always enforced (PHP + Rust):**
  - Scheme allowlist (`http` and `https` only; blocks `file://`, `gopher://`, `ftp://`, etc.).
  - Header CR/LF/NUL injection rejection.
  - Batch size cap (`1,024`) and per-response body cap (`8 MiB` default, `--max-response-bytes`).
- **Production SSRF protection (`--block-private-networks`, `--allowed-hosts`):**
  - Resolves DNS before connecting and blocks IPv4/IPv6 loopback, RFC1918 private networks, link-local / cloud metadata (`169.254.0.0/16`), CGNAT (`100.64.0.0/10`), ULA (`fc00::/7`), and IPv4-mapped private IPv6 (`::ffff:127.0.0.1`).
  - Disables HTTP auto-redirects at the `reqwest` transport layer whenever `block_private_networks` or `allowed_hosts` is active so an external URL cannot redirect to an internal IP.

### Sidecar Authentication & DoS Hardening

- **Constant-time shared-secret auth (`rust/sidecar/src/auth.rs`):** Pass `--auth-token-env RUST_BRIDGE_SIDECAR_TOKEN` to the sidecar (keeping secrets out of process argument listings) and set `RUST_BRIDGE_SIDECAR_TOKEN` in Laravel. Tokens are verified in constant time and are never included in exception context arrays.
- **Bounded frame allocation:** Incoming NDJSON lines use `AsyncReadExt::take(MAX_LINE_BYTES + 1)` so an attacker cannot force unbounded heap allocation by omitting `\n`.
- **Connection semaphore & idle timeout:** `--max-connections` (default `256`) bounds simultaneous clients via `tokio::sync::Semaphore`; `--idle-timeout-ms` (default `60000`) closes idle sockets.
- **Unix socket permissions:** Binding `unix:///path/to/sidecar.sock` sets file permissions to `0600` (owner read/write only).

### Hardened Production Sidecar Command

```bash
export RUST_BRIDGE_SIDECAR_TOKEN="<high-entropy-secret>"

./target/release/laravel-rust-bridge-sidecar \
  --listen unix:///run/laravel-rust-bridge/sidecar.sock \
  --auth-token-env RUST_BRIDGE_SIDECAR_TOKEN \
  --block-private-networks \
  --allowed-hosts api.stripe.com,api.github.com \
  --max-response-bytes 4194304 \
  --max-connections 256 \
  --idle-timeout-ms 60000
```

Verify active settings from Laravel at any time:

```bash
php artisan rust-bridge:status
```
