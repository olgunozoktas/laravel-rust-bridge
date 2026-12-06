# Architecture, Design Patterns, and Security

This document describes the design patterns, performance architecture, and defense-in-depth security controls built into `olgunozoktas/laravel-rust-bridge`.

---

## 1. Design Patterns

```mermaid
classDiagram
    class BridgeManager {
        +registerModule(RustModuleDefinition)
        +registerNativeModule(NativeModuleDefinition)
        +registerSidecarModule(SidecarModuleDefinition)
        +registerSidecar(name, SidecarEndpointConfig)
        +module(name) object
        +sidecar(name) SidecarTransportInterface
        +diagnostics(probeSidecar) BridgeDiagnostics
    }

    class RustModuleDefinition {
        <<interface>>
        +name() string
        +transport() string
        +contract() ?string
        +resolve(Application, BridgeContext) object
        +diagnose(Application, BridgeContext) ModuleDiagnostic
    }

    class NativeModuleDefinition
    class SidecarModuleDefinition
    class BridgeContext
    class NativeExtensionRegistry
    class SidecarManager

    class SidecarTransportInterface {
        <<interface>>
        +call(module, action, payload) array
        +disconnect() void
    }

    class SidecarPipelineInterface {
        <<interface>>
        +callMany(calls, idempotent) list~SidecarReply~
    }

    class SidecarTransport
    class CircuitBreakerTransport

    BridgeManager --> RustModuleDefinition : coordinates
    BridgeManager --> BridgeContext : creates
    BridgeManager --> NativeExtensionRegistry : delegates
    BridgeManager --> SidecarManager : delegates
    RustModuleDefinition <|.. NativeModuleDefinition
    RustModuleDefinition <|.. SidecarModuleDefinition
    BridgeContext --> NativeExtensionRegistry
    BridgeContext --> SidecarManager
    SidecarManager --> SidecarTransportInterface : builds & caches
    SidecarTransportInterface <|-- SidecarPipelineInterface
    SidecarPipelineInterface <|.. SidecarTransport
    SidecarPipelineInterface <|.. CircuitBreakerTransport
    CircuitBreakerTransport --> SidecarTransportInterface : decorates
```

Every abstraction exists to solve a concrete integration need across multiple Rust crates:

| Pattern | Location | Purpose |
| --- | --- | --- |
| **Ports & Adapters (Dependency Inversion)** | `src/Contracts/SidecarTransportInterface.php`, `examples/*/src/Contracts/*` | Laravel controllers and Horizon jobs depend only on typed interfaces; transport and FFI details stay isolated behind adapters. |
| **Open/Closed Polymorphic Plugin (`RustModuleDefinition`)** | `src/Contracts/RustModuleDefinition.php`, `src/Modules/{NativeModuleDefinition,SidecarModuleDefinition}.php` | Third-party Composer packages and standalone `examples/` modules plug in independent `ext-php-rs` extensions, sidecar daemons, or custom transports with zero changes to `BridgeManager`. |
| **Mediator (`BridgeContext`)** | `src/Modules/BridgeContext.php` | Passes extension registries, sidecar managers, and pre-probed health snapshots to module plugins without circular coupling back to `BridgeManager`. |
| **Flyweight + Observer (`NativeExtensionRegistry`)** | `src/Native/NativeExtensionRegistry.php`, `src/Events/NativeFallbackTriggered.php` | Caches `NativeExtensionDetector` probes per `NativeExtensionSpec` and dispatches `NativeFallbackTriggered` once per unavailable extension. |
| **Factory + Flyweight + Decorator (`SidecarManager`)** | `src/Sidecar/SidecarManager.php`, `src/Support/CircuitBreakerTransport.php` | Builds and caches persistent transports for `"default"` and any named third-party sidecar daemon, transparently decorating them with `CircuitBreakerTransport` when enabled. |
| **Strategy** | `examples/image-variants/src/{Native/NativeImageVariantGenerator,Php/GdImageVariantGenerator}.php` | Interchangeable runtime implementations selected by `BackendMode` (`auto`, `native`, `php`) with identical dimensions and comparable quality settings. |
| **Laravel Manager + Facade** | `src/BridgeManager.php`, `src/Facades/RustBridge.php` | Pure bridge coordination for `registerModule()`, `registerNativeModule()`, `registerSidecarModule()`, `registerSidecar()`, `overrideDetector()`, `module()`, `sidecar()`, `detector()`, and `diagnostics()`. |
| **Rust Plugin Registry & Reusable Server Library** | `rust/sidecar/src/{lib,module,protocol,server}.rs` | Pure `laravel_rust_bridge_sidecar` library exporting `BTreeMap<&'static str, Arc<dyn SidecarModule>>` so standalone Rust binaries (such as `laravel-rust-http-sidecar` and `laravel-rust-async-fanout-sidecar`) embed the hardened Tokio RPC server directly. |
| **Single-Responsibility Validator** | `examples/image-variants/src/Support/ImageInputValidator.php`, `examples/image-variants/rust/core/src/limits.rs` | Enforces identical size, width, quality, effort, and decompression-bomb limits across both PHP and Rust backends (forwarded from Laravel config into Rust). |
| **Immutable Value Objects** | `src/Data/*`, `examples/*/src/Data/*` (`final readonly class`) | Type-safe DTOs across FFI, RPC, and third-party extension registration boundaries with zero mutable shared state and automatic secret redaction. |

---

## 2. Performance Architecture

- **Single-pass zero-copy image decode (`examples/image-variants/rust/core/src/lib.rs`):** Calls `ImageReader::into_decoder()` once to validate dimensions before pixel allocation, then moves decoded `Rgb8`/`Rgba8` ownership via `DynamicImage::into_rgb8()` / `into_rgba8()` with zero extra pixel copy.
- **Persistent bounded worker pool (`examples/image-variants/rust/core/src/pool.rs`) + reusable scratch buffers:** A lazily initialized 2-worker pool (`OnceLock`) pairs with the calling thread to run `[768, 960, 1536]` in parallel with zero per-call `pthread_create`/`pthread_join` overhead, warm `thread_local!` `fast_image_resize::Resizer` instances, and bounded `THREAD_SCRATCH` destination buffers (eliminating per-call multi-MiB `mmap` page faults).
- **Zero-copy libwebp output writer (`vec_webp_writer`):** Custom `WebPWriterFunction` appends compressed WebP chunks directly into a pre-sized Rust `Vec<u8>`, eliminating `WebPMemoryWriter` C reallocations and a second `memcpy`.
- **Direct YUV420 lossy import (`use_argb = 0`) + adaptive `thread_level`:** Avoids an extra ARGB copy/conversion pass and enables libwebp internal macroblock threading for large variants (`≥ 600,000` pixels such as `1536x864`) while avoiding pthread wake overhead on smaller thumbnails (`768x432`, `960x540`).
- **Cached extension probe (`NativeExtensionDetector`):** Inspects `extension_loaded`, required symbols, and ABI version once per detector instance instead of six probes per call.
- **Low-allocation RPC framing (`SidecarTransport` + `rust/sidecar/src/server.rs`):** Uses sequential per-connection frame IDs (avoiding per-call CSPRNG syscalls), 64 KiB socket read/chunk buffers in PHP and Rust, reusable per-connection serialization buffers (`write_buf`), and automatic buffer shrink-back after oversized frames.

---

## 3. Defense-in-Depth Security Controls

### Image Decompression-Bomb, FFI Panic & Resource Limits

- **Panic-safe FFI boundary (`examples/image-variants/rust/ext/src/lib.rs`):** Wraps `laravel_rust_image_variants_generate_webp_variants` in `std::panic::catch_unwind` so an unexpected Rust panic converts into a PHP `PROCESSING_ERROR` exception and never unwinds across the Zend Engine C ABI.
- **Consistent configurable limits across Rust & PHP (`ImageLimits`, `ImageInputValidator`):** Enforces max input bytes (`32 MiB`), max variant count (`16`), max source dimensions (`16,384 × 16,384`), and max source pixels (`40 MP`) **before** allocating pixel buffers. Custom limits set in `config/rust_bridge.php` are forwarded directly to the Rust extension via its optional 5th parameter without redundant header parsing in PHP.
- **Job Path Safety (`GenerateScreenshotVariantsJob`):** Rejects NUL bytes, backslashes, and parent-directory traversal (`..`) segments in `sourcePath` and `outputDirectory`.

### Outbound HTTP Anti-DNS-Rebinding SSRF & Header-Injection Guards (`OutboundHttpPolicy`, `SafeDnsResolver`)

- **Always enforced (PHP + Rust):**
  - Scheme allowlist (`http` and `https` only; blocks `file://`, `gopher://`, `ftp://`, etc.).
  - Header CR/LF/NUL injection rejection.
  - Batch size cap (`1,024`), request body cap (`4 MiB`), and response body cap (`8 MiB` default, `--max-response-bytes`).
  - Process-wide response byte budget (`256 MiB` default, `--max-total-response-bytes`): all running batches on all connections share it. A body that does not fit fails with `response_budget_exceeded`, and the read stops. Kept bodies stay in the budget until the sidecar has written the reply frame (the module returns a `ReplyHold` that the connection drops after the write); a failed item gives its bytes back at once. Each kept body also reserves its reply copies before they exist: the JSON value (the body's length) and the JSON text of the frame (its exact escaped length, where a control byte becomes 6 bytes). A body whose copies do not fit is dropped with `response_budget_exceeded`. So a kept plain-text body counts about 3 times its size. Measured 2026-12-06 (8 connections, each one batch of 32 × 4 MiB bodies, default budget, 3 runs): peak RSS `2278`–`2467 MB` before the budget, `564`–`651 MB` after.
  - Automatic URL credential redaction (`user:pass@` stripped before returning URLs in responses or errors).
- **Production SSRF & DNS-rebinding protection (`--block-private-networks`, `--allowed-hosts`):**
  - Installs `SafeDnsResolver` (`examples/laravel-http/rust/core/src/dns.rs`, implementing `reqwest::dns::Resolve`) directly on `laravel-rust-client`'s HTTP connector. Every hostname resolves **once** and every returned IP is verified against `is_blocked_ip()` (IPv4/IPv6 loopback, RFC1918 private networks, link-local / cloud metadata `169.254.0.0/16`, CGNAT `100.64.0.0/10`, ULA `fc00::/7`, and IPv4-mapped private IPv6 `::ffff:127.0.0.1`) before TCP connect — eliminating DNS-rebinding TOCTOU and avoiding duplicate DNS lookups.
  - Rejects literal blocked IP addresses synchronously before touching the connector.
  - Disables HTTP auto-redirects at the `reqwest` transport layer whenever `block_private_networks` or `allowed_hosts` is active so an external host cannot redirect to an internal IP.

### Sidecar Authentication, Network Bind & DoS Hardening

- **Constant-time shared-secret auth (`rust/sidecar/src/auth.rs`):** Pass `--auth-token-env RUST_BRIDGE_SIDECAR_TOKEN` to the sidecar (keeping secrets out of process argument lists) and set `RUST_BRIDGE_SIDECAR_TOKEN` in Laravel. Tokens are compared with a `std::hint::black_box` constant-time XOR loop.
- **Token check before the payload is parsed:** the server reads only the frame envelope (`id`, `module`, `action`, `auth_token`) and keeps the payload as raw JSON text (`serde_json::value::RawValue`). A frame with a wrong token gets `UNAUTHORIZED` and never becomes a JSON tree. Measured 2026-12-06: six 4 MB frames with a wrong token raised the sidecar's peak RSS to `710 MB` before this check and to `18.5 MB` after it.
- **Per-connection auth failure cutoff:** Closes a client connection after `3` consecutive `UNAUTHORIZED` responses to deter token brute-force over persistent sockets.
- **Fail-closed non-loopback TCP bind guard:** Refuses to bind non-loopback TCP interfaces (such as `0.0.0.0:7878`) without `--auth-token-env` unless `--allow-unauthenticated-network` is explicitly passed.
- **Secret redaction in debug output:** Custom `fmt::Debug` on Rust `AuthGuard` and `Config`, plus `__debugInfo()` on PHP `SidecarTransport`, replace raw tokens with `[REDACTED]` so logs, `dd()`, and error trackers never expose secrets.
- **Bounded frame allocation:** Incoming NDJSON lines use `AsyncReadExt::take(MAX_LINE_BYTES + 1)` so a client cannot force unbounded heap allocation by omitting `\n`.
- **Process-wide fanout job budget:** `--max-inflight-jobs` (default `500000`) on the async-fanout sidecar bounds the simulated jobs that run at the same time over all connections (one `tokio::sync::Semaphore`). A call that does not fit now fails at once with `BUSY`; a call larger than the whole budget fails with `INVALID_INPUT`. Measured 2026-12-06 (8 connections, each 250,000 jobs of 3 s, `--worker-threads 1`, 2 runs): peak RSS `776` / `773 MB` before (8 calls ran), `193` / `190 MB` after (2 ran, 6 got `BUSY`).
- **Connection semaphore & idle timeout:** `--max-connections` (default `256`) bounds simultaneous clients via `tokio::sync::Semaphore`; `--idle-timeout-ms` (default `60000`) closes idle sockets; `--worker-threads` (default `2`) sets the Tokio worker count.
- **Atomic `0600` Unix socket creation:** Sets `umask(0o177)` around `UnixListener::bind()` (closing the `bind` → `chmod` race window), enforces `0600` permissions, and unlinks the owned socket cleanly on graceful shutdown.
- **Idempotent-only transport retry (`SidecarTransport`):** Automatic reconnect-and-retry after a reused persistent socket closes mid-flight is disabled by default (`$idempotent = false`) so write RPCs cannot execute twice if the sidecar completed the first request before disconnecting. Only explicitly marked idempotent calls (`system.health`, `GET`/`HEAD`/`OPTIONS`-only HTTP batches, pure simulated waits) retry automatically.

### Hardened Production Sidecar Command

```bash
export RUST_BRIDGE_SIDECAR_TOKEN="<high-entropy-secret>"

./target/release/laravel-rust-http-sidecar \
  --listen unix:///run/laravel-rust-bridge/http-sidecar.sock \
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
