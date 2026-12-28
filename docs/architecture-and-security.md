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
- **Fork-safe persistent bounded worker pool (`examples/image-variants/rust/core/src/pool.rs`) + reusable scratch buffers:** A lazily initialized 2-worker pool keyed by `std::process::id()` over a bounded `mpsc::sync_channel(HELPER_WORKERS * 2)` pairs with the calling thread to run `[768, 960, 1536]` in parallel with zero per-call `pthread_create`/`pthread_join` overhead, warm `thread_local!` `fast_image_resize::Resizer` instances (reset via RAII `ResizerResetGuard` whenever `needed_bytes > MAX_RETAINED_SCRATCH_BYTES`), and fallible `try_reserve_exact`-guarded `THREAD_SCRATCH` destination buffers. Under saturation (`TrySendError::Full`), tasks fall back inline; on `Disconnected`, the dead pool is evicted from `POOL_STATE`. An `Arc<AtomicBool>` cancel flag + RAII `PendingDrainGuard` guarantees zero orphaned helper tasks holding `Arc<DecodedPixels>` on error return. If a PHP-FPM / Horizon process calls POSIX `fork()`, the child detects the PID change and initializes a fresh pool (falling back cleanly to inline execution if thread spawn is unavailable). Every worker task is wrapped in `std::panic::catch_unwind` and all target widths/limits are pre-validated before dispatch.
- **Zero-copy libwebp output writer (`vec_webp_writer`):** Custom `WebPWriterFunction` appends compressed WebP chunks directly into a fallibly `try_reserve`-allocated Rust `Vec<u8>`, eliminating `WebPMemoryWriter` C reallocations, a second `memcpy`, and uncatchable OOM aborts.
- **Direct YUV420 lossy import (`use_argb = 0`) + contention-free adaptive `thread_level`:** Avoids an extra ARGB copy/conversion pass and enables libwebp internal macroblock threading (`thread_level = 1`) only on single-variant calls and the calling thread's largest variant (`≥ 600,000` pixels such as `1536x864`), disabling nested `thread_level = 1` inside `VariantPool` helper worker threads to eliminate pthread oversubscription.
- **Cached extension probe (`NativeExtensionDetector`) & cached OS page size (`async-fanout`):** Inspects `extension_loaded`, required symbols, and ABI version once per detector instance instead of six probes per call; `examples/async-fanout` caches Linux `sysconf(_SC_PAGESIZE)` in `OnceLock<u64>`.
- **Zero-`setsockopt` common-path RPC framing (`SidecarTransport`, `PipelinedExchange` & `rust/sidecar/src/server.rs`):** Uses sequential per-connection frame IDs (avoiding per-call CSPRNG syscalls), tracks `$timeoutDirty` in `SidecarTransport::exchange()` to drop common-path `setsockopt` syscalls from **6 → 0** while tightening/restoring socket timeouts whenever a slow or multi-chunk write/read occurs, uses bounded 64 KiB monotonic write/read slices in both `SidecarTransport::exchange()` and `PipelinedExchange` (streaming directly from `$frames[$frameIdx]` without `implode()` peak memory doubling, enforcing configurable `maxBatchResponseBytes` default `64 MiB` + inner `fread()` `$deadlineNs` checks, retrying `EINTR` via scoped `set_error_handler()` without clobbering `error_get_last()`, breaking immediately on `fread() === false` or peer EOF / 3 consecutive zero-byte writes), POSIX `fork()` PID guard (`$streamOwnerPid`) on persistent sockets, accurate `connect(?bool &$reused)` tracking (eliminating false double-retry after `feof()` reconnect), reusable per-connection serialization buffers (`write_buf`), and automatic buffer shrink-back after oversized frames.
- **Fused single-pass SIMD UTF-8 response validation (`examples/laravel-http/rust/core`):** Runs `String::from_utf8(body)` directly on the common valid-UTF-8 fast path (fusing 3 scans into 1 SIMD pass with zero buffer copy), falling back on binary non-UTF-8 payloads to single-pass `utf8_lossy_metrics()` before allocating any lossy `String`.

---

## 3. Defense-in-Depth Security Controls

### Image Decompression-Bomb, Upscaling Bomb, FFI Panic & Resource Limits

- **Panic-safe FFI boundary (`examples/image-variants/rust/ext/src/lib.rs`):** Wraps `laravel_rust_image_variants_generate_webp_variants` in `std::panic::catch_unwind` so an unexpected Rust panic converts into a PHP `PROCESSING_ERROR` exception and never unwinds across the Zend Engine C ABI. Enforces `widths.len() <= limits.max_variants` before allocating the target width vector, clamps `max_source_width`/`max_source_height` to `MAX_DIMENSION` (`16,383`) via AnTT-verified `clamp_dimension_limit`, and clamps `max_source_pixels` to `MAX_DIMENSION^2` (`268,402,689`) via AnTT-verified `clamp_source_pixels_limit`.
- **Consistent configurable limits across Rust & PHP (`ImageLimits`, `ImageInputValidator`, `GdImageVariantGenerator`):** Rejects non-positive limits (`<= 0`), asserts `is_int($width)` in `validateParameters()`, clamps source dimension ceilings to `MAX_DIMENSION` (`16,383`) and `max_source_pixels` to `MAX_DIMENSION^2`, and enforces max input bytes (`32 MiB`), max variant count (`16`), max source and output dimensions (`16,383 × 16,383`), and max source **and target variant** pixels (`40 MP`) **before** allocating pixel buffers or GD canvases — plus re-validates decoded `imagesx()`/`imagesy()` post-decode, checks `imagepalettetotruecolor() === false`, and wraps `ob_start()`/`ob_get_clean()` in `try/finally` in PHP GD — blocking both decompression bombs and upscaling memory bombs (`100×100 → 16,383×16,383`). Custom limits set in `config/rust_bridge.php` are forwarded directly to the Rust extension via its optional 5th parameter without redundant header parsing in PHP.
- **Job Path & Size Safety (`GenerateScreenshotVariantsJob`):** Rejects leading `/` (absolute paths), NUL bytes, backslashes, and parent-directory traversal (`..`) segments in `sourcePath` and `outputDirectory` both in `__construct()` and again in `handle()` (defending against tampered deserialized queue payloads), and verifies `$storage->size()` against `maxInputBytes` before reading file contents into memory.

### Outbound HTTP Anti-DNS-Rebinding SSRF & Header-Injection Guards (`OutboundHttpPolicy`, `SafeDnsResolver`)

- **Always enforced (PHP + Rust):**
  - Scheme allowlist (`http` and `https` only; blocks `file://`, `gopher://`, `ftp://`, etc.).
  - Header CR/LF/NUL injection rejection in both PHP (`HttpBatchRequest` validates `method`, `contentType`, and `headers`) and Rust (`HeaderName`/`HeaderValue` syntax validation + blocking `Host` header overrides whenever `allowed_hosts` is configured).
  - Batch size cap (`1,024`), request body cap (`4 MiB`), per-response header cap (`64 KiB`, `max_response_headers_bytes`), response body cap (`8 MiB` default, `--max-response-bytes`), CLI `--timeout-ms`/`--connect-timeout-ms` validated to `1..=MAX_ITEM_TIMEOUT_MS` (`300,000` ms), and overall batch wall-clock deadline (`max_batch_timeout_ms`) clamped to `1..=86,400,000` ms via AnTT-verified `clamp_max_batch_timeout_ms` + `Instant::checked_add` and `clamp_batch_deadline_ms`, with `remaining.is_zero()` and `saturating_add` guards inside the chunk loop.
  - Process-wide response byte budget (`256 MiB` default, `--max-total-response-bytes`): all running batches on all connections share it. Response header bytes are capped and budgeted before reading the body and extracted into `BTreeMap` only after body validation succeeds. Valid UTF-8 bodies take the zero-copy `String::from_utf8` SIMD fast path; non-UTF-8 bodies compute exact lossy byte length and JSON escaped length in a single zero-copy pass (`utf8_lossy_metrics`) and verify both `max_response_body_bytes` and `ByteBudget` **before** calling `String::from_utf8_lossy`. Kept bodies stay in the budget until the sidecar has written the reply frame (`ReplyHold`); a failed item gives its bytes back at once. Measured 2026-12-06 (8 connections, each one batch of 32 × 4 MiB bodies, default budget, 3 runs): peak RSS `2278`–`2467 MB` before the budget, `564`–`651 MB` after.
  - Automatic URL credential redaction (`user:pass@` stripped from both response `url` metadata and `error_message` strings; when `Url::parse` fails, scans up to whitespace/control characters using `rfind('@')` so malformed URLs with `/`, `?`, or `#` in userinfo like `https://alice:p?secret@badhost/v1` never leak credentials, while preserving `@` in valid URL query strings).
- **Production SSRF & DNS-rebinding protection (`--block-private-networks`, `--allowed-hosts`):**
  - Fails fast (exit code `2`) on **any** invalid host pattern in `--allowed-hosts` (never silently dropping malformed entries) or when `--allowed-hosts` parses to zero valid patterns.
  - Installs `SafeDnsResolver` (`examples/laravel-http/rust/core/src/dns.rs`, implementing `reqwest::dns::Resolve`) directly on `laravel-rust-client`'s HTTP connector, relying strictly on typed `err.is::<SsrfBlockedDnsError>()` downcasting (so URL-spoofed `SSRF_DNS_BLOCKED:` strings cannot forge `policy_blocked`). Every hostname resolves **once** and every returned IP is verified against `is_blocked_ip()` (IPv4/IPv6 loopback, RFC1918 private networks, link-local / cloud metadata `169.254.0.0/16`, CGNAT `100.64.0.0/10`, RFC 7526 `192.88.99.0/24`, ULA `fc00::/7`, reserved `fe00::/9`, RFC 6666 `100::/64`, RFC 9780 `100:0:0:1::/64`, RFC 9602 SRv6 `5f00::/16`, RFC 2928/5180/4843/7343 `2001::/23`, RFC 9637 `3fff::/20`, NAT64/SIIT/6to4/Teredo/IPv4-compatible/Class-E, and IPv4-mapped private IPv6 `::ffff:127.0.0.1`) before TCP connect — eliminating DNS-rebinding TOCTOU and avoiding duplicate DNS lookups.
  - Rejects literal blocked IP addresses synchronously before touching the connector.
  - Disables HTTP auto-redirects at the `reqwest` transport layer whenever `block_private_networks` or `allowed_hosts` is active so an external host cannot redirect to an internal IP.

### Sidecar Authentication, Network Bind, Lifecycle & DoS Hardening

- **Branchless constant-time shared-secret auth, move semantics & Drop zeroization (`rust/sidecar/src/auth.rs`, `cli.rs`):** Pass `--auth-token-env RUST_BRIDGE_SIDECAR_TOKEN` to the sidecar (keeping secrets out of process argument lists) and set `RUST_BRIDGE_SIDECAR_TOKEN` in Laravel. Tokens are compared with a branchless `std::hint::black_box` constant-time XOR loop, empty/whitespace-only tokens are rejected fail-closed (`try_with_token` + `with_token`), `CommonOptions::take_auth_guard(&mut self)` moves the secret out without cloning, and both `AuthGuard` and `CommonOptions` volatile-zeroize secret bytes on `Drop`.
- **Token check before the payload is parsed & pre-auth/drain write bounds:** the server reads only the frame envelope (`id`, `module`, `action`, `auth_token`) and keeps the payload as raw JSON text (`serde_json::value::RawValue`). Unauthenticated connections must authenticate within a fixed `5s` pre-auth deadline, `UNAUTHORIZED` responses never reset `consecutive_blank_lines`, and response write timeouts are clamped via AnTT-verified `effective_write_timeout_ms` to remaining pre-auth and shared global shutdown-drain deadlines. Measured 2026-12-06: six 4 MB frames with a wrong token raised the sidecar's peak RSS to `710 MB` before envelope auth and to `18.5 MB` after it.
- **Coupled per-connection auth failure cutoff (Rust + PHP):** The Rust sidecar closes a client connection after `3` consecutive `UNAUTHORIZED` responses; PHP's `SidecarTransport` mirrors this per-connection counter (`$consecutiveUnauthorized`, reset on any non-`UNAUTHORIZED` reply or `disconnect()`), disconnects immediately on reaching `3` (never caching a server-closed socket), and classifies remaining pipelined batch calls as `abortedInBatch`.
- **Pre-bind fail-closed non-loopback TCP guard:** Pre-resolves TCP bind targets via `tokio::net::lookup_host` and validates every candidate `SocketAddr` is loopback **before** invoking `TcpListener::bind()` when `--auth-token-env` is unset (unless `--allow-unauthenticated-network` is explicitly passed), eliminating any post-bind exposure window.
- **Secret redaction in debug output:** Custom `fmt::Debug` on Rust `AuthGuard`, `RpcRequest`, and `CommonOptions`, plus `__debugInfo()` on PHP `SidecarTransport` and `SidecarEndpointConfig`, replace raw tokens with `[REDACTED]` so logs, `dd()`, and error trackers never expose secrets.
- **Bounded frame allocation (client + server), finite positive timeout bounds & configurable batch caps:** Client-side `SidecarTransport`, `PipelinedExchange`, `CircuitBreakerTransport`, and `SidecarEndpointConfig` reject non-finite, `<= 0.0`, or `> 86_400.0` timeouts/cooldowns (backed by AnTT-verified `PipelinedExchange::timeoutBudgetNs`), `maxBatchCalls < 1`, and `maxResponseBytes`/`maxBatchResponseBytes < 512`. `SidecarTransport::encodeFrame()` enforces the `4 MiB` request cap (`SidecarTransport::MAX_REQUEST_FRAME_BYTES`), `callMany()` enforces `maxBatchCalls` (default `256`) and `maxBatchResponseBytes` (default `64 MiB`), server-side NDJSON reads use `AsyncReadExt::take(MAX_LINE_BYTES + 1)`, and server-side response serialization enforces `--max-frame-response-bytes` (default `16 MiB`, floor `MIN_MAX_RESPONSE_BYTES = 512` via AnTT-verified `effective_max_response_bytes`) with `RESPONSE_TOO_LARGE` fallback frames routed through `BoundedFrameWriter`.
- **Circuit breaker isolation, unified CLOSED reset & monotonic clock (`CircuitBreakerTransport`, `SidecarTransport`):** Uses monotonic `hrtime(true) / 1e9` (immune to NTP wall-clock jumps), distinguishes local pre-send validation errors (`isLocalRequestError()`) from live remote RPC replies (`provesSidecarReachable()`), unifies CLOSED-state failure counter reset on `provesSidecarReachable()` across `call()` and `callMany()`, and marks downstream batch calls aborted after a caller-induced rejection (`MALFORMED_JSON`, `FRAME_TOO_LARGE`, `INVALID_REQUEST_ID`, or 3× `UNAUTHORIZED` across calls) as `abortedInBatch()` (`transport_failure => false`) so healthy sidecars never trip the circuit breaker.
- **Process-wide fanout job budget & Tokio fairness (`examples/async-fanout`):** `--max-inflight-jobs` (default `500000`) bounds concurrent jobs across all connections (`tokio::sync::Semaphore`). `delay_ms` is validated before permit acquisition, spawn/join loops yield periodically via `tokio::task::yield_now().await`, and the mid-wait RSS sampler runs under an RAII `AbortOnDrop` guard. Measured 2026-12-06 (8 connections, each 250,000 jobs of 3 s, `--worker-threads 1`, 2 runs): peak RSS `776` / `773 MB` before (8 calls ran), `193` / `190 MB` after (2 ran, 6 got `BUSY`).
- **Bounded connection semaphore, idle timeout, fail-safe signal registration & global watch-based graceful shutdown:** `--max-connections` (default `256`, bounded `1..=65_535` via `MAX_CONNECTIONS` and AnTT-verified `effective_max_connections`, preventing `Semaphore::new()` panics) bounds simultaneous clients; `--idle-timeout-ms` (default `60000`) closes idle sockets; `--worker-threads` (default `2`) sets the Tokio worker count. Failed `SIGINT`/`SIGTERM` signal registration logs a warning and awaits `std::future::pending()` instead of exiting on startup. On shutdown, the server broadcasts a single shared `watch::channel::<Option<tokio::time::Instant>>(None)` global drain deadline (waking idle connections and aborting incomplete partial lines immediately while capping post-RPC flushes under one global deadline); a dropped `watch::Sender` (`Err(_)`) is handled identically to shutdown with zero CPU busy-spin.
- **Atomic `0600` Unix socket creation, sibling `flock()`, async liveness probe & inode-verified cleanup:** Guards stale-socket check + unlink + bind with an advisory `flock(LOCK_EX | LOCK_NB)` on a sibling `<socket>.lock` file, probes existing sockets asynchronously via `tokio::net::UnixStream::connect` with a short timeout, sets `umask(0o177)` under a mutex around `UnixListener::bind()`, and verifies socket type and `(st_dev, st_ino)` before any `set_permissions(0o600)` or `SocketFileGuard` unlink.
- **Laravel Octane, DI & POSIX `fork()` lifecycle management:** `RustBridgeServiceProvider` binds `SidecarPipelineInterface::class`, flushes resolved modules on both `$event->sandbox` and `$this->app` for Octane `RequestTerminated`, `TaskTerminated`, and `TickTerminated`, guards shutdown resolution with `$app->isShared($abstract)` (never instantiating non-shared bindings) while disconnecting shared `SidecarManager`, `SidecarTransport`, `CircuitBreakerTransport`, `SidecarTransportInterface`, and `SidecarPipelineInterface` instances on `WorkerStopping`. `SidecarManager::resolveConfig()` indexes `$config->get('rust_bridge.sidecars', [])[$name]` directly (supporting dot-containing names), `BridgeManager::module($name, ?Application $app)` threads the resolving sandbox container without polluting root cache, and `SidecarTransport` guards persistent sockets with `$streamOwnerPid` across POSIX `fork()`.
- **Idempotent-only transport retry (`SidecarTransport`):** Automatic reconnect-and-retry after a reused persistent socket closes mid-flight is disabled by default (`$idempotent = false`), never retries a timed-out write, and uses `connect(?bool &$reused)` so a fresh socket reopened after `feof()` or `fork()` is never falsely retried. Only explicitly marked idempotent calls (`system.health`, `GET`/`HEAD`/`OPTIONS`-only HTTP batches, pure simulated waits) retry automatically on a genuinely reused socket.
- **Formal verification (`docs/formal/SidecarPipeline.tla` & AnTT):** Exhaustively verified with TLA+ / TLC across 25 coupled non-tautological safety invariants (`fixed.cfg`: 234,771 states generated / 44,341 distinct states, depth 6, 0 errors; all 25 `buggy-*.cfg` counterexamples exit 12) and 35 AnTT Polyglot proofs (15 contracts, 20 overflow guards, 0 refused) across Rust and PHP.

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
