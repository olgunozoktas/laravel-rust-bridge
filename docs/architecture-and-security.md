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
- **Fork-safe persistent bounded worker pool (`examples/image-variants/rust/core/src/pool.rs`) + reusable scratch buffers:** A lazily initialized 2-worker pool keyed by `std::process::id()` over a bounded `mpsc::sync_channel(HELPER_WORKERS * 2)` pairs with the calling thread to run `[768, 960, 1536]` in parallel with zero per-call `pthread_create`/`pthread_join` overhead, warm `thread_local!` `fast_image_resize::Resizer` instances (reset unconditionally on scope exit via RAII `ResizerResetGuard` whenever `resizer.size_of_internal_buffers() > MAX_RETAINED_SCRATCH_BYTES`, preventing permanent RSS retention after large-source downscales to small target widths), and fallible `try_reserve_exact`-guarded `THREAD_SCRATCH` destination buffers. Under saturation (`TrySendError::Full`), tasks fall back inline; on `Disconnected`, the dead pool is evicted from `POOL_STATE`. An `Arc<AtomicBool>` cancel flag + RAII `PendingDrainGuard` guarantees zero orphaned helper tasks holding `Arc<DecodedPixels>` on error return. If a PHP-FPM / Horizon process calls POSIX `fork()`, the child detects the PID change and initializes a fresh pool (falling back cleanly to inline execution if thread spawn is unavailable). Every worker task is wrapped in `std::panic::catch_unwind` and all target widths/limits are pre-validated before dispatch.
- **Zero-copy libwebp output writer (`vec_webp_writer`):** Custom `WebPWriterFunction` appends compressed WebP chunks directly into a fallibly `try_reserve`-allocated Rust `Vec<u8>`, eliminating `WebPMemoryWriter` C reallocations, a second `memcpy`, and uncatchable OOM aborts.
- **Direct YUV420 lossy import (`use_argb = 0`) + contention-free adaptive `thread_level`:** Avoids an extra ARGB copy/conversion pass and enables libwebp internal macroblock threading (`thread_level = 1`) only on single-variant calls and the calling thread's largest variant (`≥ 600,000` pixels such as `1536x864`), disabling nested `thread_level = 1` inside `VariantPool` helper worker threads to eliminate pthread oversubscription.
- **Cached extension probe (`NativeExtensionDetector`) & cached OS page size (`async-fanout`):** Inspects `extension_loaded`, required symbols, and ABI version once per detector instance instead of six probes per call; `examples/async-fanout` caches Linux `sysconf(_SC_PAGESIZE)` in `OnceLock<u64>`.
- **Zero-`setsockopt` common-path RPC framing (`SidecarTransport`, `PipelinedExchange` & `rust/sidecar/src/server.rs`):** Uses sequential per-connection frame IDs (avoiding per-call CSPRNG syscalls), tracks `$timeoutDirty` in `SidecarTransport::exchange()` to drop common-path `setsockopt` syscalls from **6 → 0** while tightening/restoring socket timeouts whenever a slow or multi-chunk write/read occurs, uses bounded 64 KiB monotonic write/read slices in both `SidecarTransport::exchange()` and `PipelinedExchange` (streaming directly from `$frames[$frameIdx]` without `implode()` peak memory doubling, enforcing configurable `maxBatchResponseBytes` default `64 MiB` + inner `fread()` `$deadlineNs` checks, retrying `EINTR` via scoped `set_error_handler()` without clobbering `error_get_last()`, breaking immediately on `fread() === false` or peer EOF / 3 consecutive zero-byte writes), POSIX `fork()` PID guard (`$streamOwnerPid`) on persistent sockets, accurate `connect(?bool &$reused)` tracking (eliminating false double-retry after `feof()` reconnect), reusable per-connection serialization buffers (`write_buf`), and automatic buffer shrink-back after oversized frames.
- **Fused single-pass SIMD UTF-8 validation, SWAR `json_text_len()`, `Content-Length` pre-sizing, zero-alloc wildcard allowlist, `LazyLock` null payload & zero-DOM `handle_raw` fast path (`examples/laravel-http`, `examples/async-fanout`, `rust/sidecar`):** Pre-sizes HTTP response body buffers via fallible `body.try_reserve(content_length.min(limit).min(256 KiB))`, matches `*.domain` outbound allowlists with zero-alloc `strip_suffix()` prefix checks, runs `String::from_utf8(body)` directly on the valid-UTF-8 fast path, counts JSON escape overhead with safe 8-byte SWAR printable-ASCII word scanning in `budget::json_text_len()`, reuses a `LazyLock<Box<RawValue>>` `"null"` literal when request `payload` is omitted, and implements opt-in `SidecarModule::handle_raw` / `handle_raw_held` (`serde_json::value::RawValue`) in both `LaravelHttpModule` and `AsyncFanoutModule` to eliminate double `serde_json::Value` DOM trees on the connection hot path while preserving `ReplyHold` memory budgeting.

---

## 3. Defense-in-Depth Security Controls

### Image Decompression-Bomb, Upscaling Bomb, FFI Panic & Resource Limits

- **Panic-safe FFI boundary (`examples/image-variants/rust/ext/src/lib.rs`):** Wraps `laravel_rust_image_variants_generate_webp_variants` in `std::panic::catch_unwind` so an unexpected Rust panic converts into a PHP `PROCESSING_ERROR` exception and never unwinds across the Zend Engine C ABI. Accepts `widths: &ZendHashTable` directly so `widths.len() <= limits.max_variants` is enforced **inside** `catch_unwind` before allocating a single `Vec<u32>` (preventing pre-guard FFI OOM), clamps `max_source_width`/`max_source_height` to `MAX_DIMENSION` (`16,383`) via AnTT-verified `clamp_dimension_limit`, clamps `max_source_pixels` to `MAX_DIMENSION^2` (`268,402,689`) via AnTT-verified `clamp_source_pixels_limit`, upper-clamps `max_variants` to `MAX_ALLOWED_VARIANTS` (`64`) via AnTT-verified `clamp_max_variants_limit`, and clamps `max_total_output_pixels` to `MAX_TOTAL_OUTPUT_PIXELS_LIMIT` (`4 × MAX_DIMENSION^2` = `1,073,610,756`) via AnTT-verified `clamp_total_output_pixels_limit`.
- **Consistent configurable limits across Rust & PHP (`ImageLimits`, `ImageInputValidator`, `GdImageVariantGenerator`):** Rejects non-positive limits (`<= 0`), asserts `is_int($width)` in `validateParameters()`, clamps source dimension ceilings to `MAX_DIMENSION` (`16,383`), `max_source_pixels` to `MAX_DIMENSION^2`, `max_variants` to `64`, and `max_total_output_pixels` to `4 × MAX_DIMENSION^2`, and enforces max input bytes (`32 MiB`), max variant count (`16`), max source and output dimensions (`16,383 × 16,383`), max source **and per-variant** pixels (`40 MP`), and **aggregate output pixels across all variants (`80 MP` default)** **before** allocating pixel buffers or GD canvases (in `render_all_parallel`, `profile_webp_variants`, and `GdImageVariantGenerator`) — plus re-validates decoded `imagesx()`/`imagesy()` post-decode, checks `imagepalettetotruecolor() === false`, and wraps `ob_start()`/`ob_get_clean()` in `try/finally` in PHP GD — blocking decompression bombs, single-variant upscaling bombs (`100×100 → 16,383×16,383`), and multi-variant upscaling bombs (`16 × 39 MP` from a `100×100` source). Custom limits set in `config/rust_bridge.php` are forwarded directly to the Rust extension via its optional 5th parameter without redundant header parsing in PHP.
- **Job Path & Bounded Stream Size Safety (`GenerateScreenshotVariantsJob`):** Rejects leading `/` (absolute paths), NUL bytes, backslashes, and parent-directory traversal (`..`) segments in `sourcePath` and `outputDirectory` both in `__construct()` and again in `handle()` (defending against tampered deserialized queue payloads), verifies `$storage->size()` against `maxInputBytes`, and reads file bytes through bounded `$storage->readStream()` + `stream_get_contents($stream, $maxInputBytes + 1)` inside `try/finally` (`fclose`), rejecting TOCTOU-inflated objects whenever `strlen($bytes) > $maxInputBytes`.

### Outbound HTTP Anti-DNS-Rebinding SSRF & Header-Injection Guards (`OutboundHttpPolicy`, `SafeDnsResolver`)

- **Always enforced (PHP + Rust):**
  - Scheme allowlist (`http` and `https` only; blocks `file://`, `gopher://`, `ftp://`, etc.) and canonicalized `parsed.as_str().to_owned()` URL forwarding after `validate_url_preflight()` to eliminate URL parser differentials between preflight and HTTP transport.
  - Header CR/LF/NUL injection rejection in both PHP (`HttpBatchRequest` validates `method`, `contentType`, and `headers`) and Rust (`HeaderName`/`HeaderValue` syntax validation + blocking `Host` header overrides whenever `allowed_hosts` is configured).
  - Batch size cap (`1,024`), AnTT-verified concurrency cap (`1..=1,024` via `clamp_concurrency`), request body cap (`4 MiB`), per-response header cap (`64 KiB`, `max_response_headers_bytes`), response body cap (`8 MiB` default, `--max-response-bytes`), CLI `--timeout-ms`/`--connect-timeout-ms` validated to `1..=MAX_ITEM_TIMEOUT_MS` (`300,000` ms), and overall batch wall-clock deadline (`max_batch_timeout_ms`) clamped to `1..=86,400,000` ms via AnTT-verified `clamp_max_batch_timeout_ms` + `Instant::checked_add` and `clamp_batch_deadline_ms`, with `remaining.is_zero()` and `saturating_add` guards inside the chunk loop.
  - Process-wide response byte budget (`256 MiB` default, `--max-total-response-bytes`): all running batches on all connections share it. Response header bytes are capped and budgeted before reading the body and extracted into `BTreeMap` only after body validation succeeds. Valid UTF-8 bodies take the zero-copy `String::from_utf8` SIMD fast path with SWAR 8-byte `json_text_len()` (keeping non-ASCII multibyte UTF-8 bytes `>= 0x80` on the 8-byte SWAR fast path); non-UTF-8 bodies compute exact lossy byte length and JSON escaped length in a single zero-copy pass (`utf8_lossy_metrics`) and verify both `max_response_body_bytes` and `ByteBudget` **before** calling `String::from_utf8_lossy`. Kept bodies stay in the budget until the sidecar has written the reply frame (`ReplyHold`); a failed item gives its bytes back at once. Measured 2026-12-06 (8 connections, each one batch of 32 × 4 MiB bodies, default budget, 3 runs): peak RSS `2278`–`2467 MB` before the budget, `564`–`651 MB` after.
  - Automatic URL credential & sensitive-header redaction (requests AND responses): `user:pass@` and user-only credentials (including malformed whitespace userinfo and chained/embedded inner `://` URLs) are stripped from response `url` metadata, `error_message` strings, Rust `HttpBatchItem` & `HttpBatchItemResponse` `fmt::Debug`, and PHP `HttpBatchRequest::__debugInfo()` & `HttpBatchResponse::__debugInfo()`, while preserving `@` in query strings. Sensitive request and response headers (`authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `x-api-key`, `*token*`, `*secret*`, `*key*`) are redacted as `[REDACTED]`, and both `$url` and `$headers` are annotated with `#[\SensitiveParameter]` across `HttpBatchRequest::__construct()`, `get()`, and `postJson()`.
- **Production SSRF & DNS-rebinding protection (`--block-private-networks`, `--allowed-hosts`):**
  - Fails fast (exit code `2`) on **any** invalid host pattern in `--allowed-hosts` (never silently dropping malformed entries) or when `--allowed-hosts` parses to zero valid patterns.
  - Installs `SafeDnsResolver` (`examples/laravel-http/rust/core/src/dns.rs`, implementing `reqwest::dns::Resolve`) directly on `laravel-rust-client`'s HTTP connector, relying strictly on typed `err.is::<SsrfBlockedDnsError>()` downcasting (so URL-spoofed `SSRF_DNS_BLOCKED:` strings cannot forge `policy_blocked`). Every hostname resolves **once** and every returned IP is verified against `is_blocked_ip()` (IPv4/IPv6 loopback, RFC1918 private networks, link-local / cloud metadata `169.254.0.0/16`, CGNAT `100.64.0.0/10`, RFC 7526 `192.88.99.0/24`, ULA `fc00::/7`, reserved `fe00::/9`, RFC 6666 `100::/64`, RFC 9780 `100:0:0:1::/64`, RFC 9602 SRv6 `5f00::/16`, RFC 2928/5180/4843/7343 `2001::/23`, RFC 9637 `3fff::/20`, NAT64/SIIT/6to4/Teredo/IPv4-compatible/Class-E, and IPv4-mapped private IPv6 `::ffff:127.0.0.1`) before TCP connect — eliminating DNS-rebinding TOCTOU and avoiding duplicate DNS lookups.
  - Rejects literal blocked IP addresses synchronously before touching the connector.
  - Disables HTTP auto-redirects at the `reqwest` transport layer whenever `block_private_networks` or `allowed_hosts` is active so an external host cannot redirect to an internal IP.

### Sidecar Authentication, Network Bind, Lifecycle & DoS Hardening

- **Branchless constant-time shared-secret auth, consistent trimming, move semantics & full heap zeroization (`rust/sidecar/src/auth.rs`, `cli.rs`, `protocol.rs`, `connection.rs`):** Pass `--auth-token-env RUST_BRIDGE_SIDECAR_TOKEN` to the sidecar (keeping secrets out of process argument lists) and set `RUST_BRIDGE_SIDECAR_TOKEN` in Laravel. Tokens are trimmed consistently across Rust (`AuthGuard`, `CommonOptions`, zeroizing the original allocation when trimmed) and PHP (`trim()`), compared with a branchless `std::hint::black_box` constant-time XOR loop, and rejected fail-closed when blank. `CommonOptions::take_auth_guard(&mut self)` moves the secret out without cloning, and `AuthGuard`, `CommonOptions`, `RpcRequest`, `RequestEnvelope`, `ZeroizingBufReader` (fixed `Box<[u8]>` zeroized immediately on `consume()` and `Drop`), and `LineBuf` (zeroized on growth reallocation, clear, shrink, and `Drop`) volatile-zeroize secret bytes whenever auth is enabled.
- **Stack-trace, JSON & debug secret redaction (`SidecarTransport`, `CircuitBreakerTransport`, `PipelinedExchange`, `SidecarEndpointConfig`, `HttpBatchRequest`, `HttpBatchResponse`, Rust `fmt::Debug`):** Every PHP method receiving raw encoded NDJSON frames, RPC payloads, config arrays, URLs, or request headers containing secrets (`SidecarTransport::call/encodeFrame/exchange/writeSliceWithEintrRetry()`, `CircuitBreakerTransport::call()`, `PipelinedExchange::run()`, `SidecarEndpointConfig::fromArray()`, `HttpBatchRequest::__construct/get/postJson()`) and constructors accepting `$authToken` annotate those arguments with `#[\SensitiveParameter]` so exception stack traces never leak plaintext secrets. `SidecarEndpointConfig` implements `JsonSerializable` redacting `authToken` as `[REDACTED]`, matching `__debugInfo()` on `SidecarEndpointConfig`, `SidecarTransport`, `HttpBatchRequest`, and `HttpBatchResponse`, and Rust `fmt::Debug` on `AuthGuard`, `RpcRequest`, `CommonOptions`, `HttpBatchItem`, and `HttpBatchItemResponse`.
- **NDJSON CR/LF injection prevention, cancel-safe zeroizing framing, early auth promotion & drain-bounded dispatch (`rust/sidecar/src/protocol.rs`, `connection.rs`):** Validates `RawValue` results in `dispatch_frame_wire_held()` against raw `\n`/`\r` (compacting valid pretty-printed JSON or returning `SERIALIZATION_ERROR`) AND rejects any `b'\n'` or `b'\r'` in `BoundedFrameWriter::write()`, guaranteeing no module can inject extra NDJSON frames. Reads frames via cancel-safe `read_line_into(&mut reader, &mut line_buf, max_remaining)` backed by `ZeroizingBufReader`; checks `line_buf.len() > MAX_LINE_BYTES` **before** `std::str::from_utf8()`; promotes `authenticated = true` immediately after `dispatch_frame_wire_held()` returns `Ok(...)` with `!is_unauthorized && !is_invalid_request_id` (BEFORE `compute_write_timeout()`, so valid first authenticated RPCs running `>= 5s` deliver their `ok: true` response cleanly under `idle_timeout`); closes the connection cleanly on `INVALID_REQUEST_ID` and Tier-3 empty-id `RESPONSE_TOO_LARGE` fallback (matching `FRAME_TOO_LARGE`, `MALFORMED_JSON`, and PHP `SidecarTransport::REQUEST_REJECTION_CODES`); bounds in-flight `dispatch_frame_wire_held()` with `tokio::time::timeout_at(drain_deadline, ...)`; keeps unauthenticated connections under a `5s` pre-auth deadline; clamps write timeouts via AnTT-verified `effective_write_timeout_ms`.
- **Coupled per-connection auth failure cutoff (Rust + PHP):** The Rust sidecar closes a client connection after `3` consecutive `UNAUTHORIZED` responses; PHP's `SidecarTransport` mirrors this per-connection counter (`$consecutiveUnauthorized`, reset on any non-`UNAUTHORIZED` reply or `disconnect()`), disconnects immediately on reaching `3` (never caching a server-closed socket), and classifies remaining pipelined batch calls as `abortedInBatch`.
- **Pre-bind fail-closed non-loopback TCP guard:** Pre-resolves TCP bind targets via `tokio::net::lookup_host` and validates every candidate `SocketAddr` is loopback **before** invoking `TcpListener::bind()` when `--auth-token-env` is unset (unless `--allow-unauthenticated-network` is explicitly passed), eliminating any post-bind exposure window.
- **Bounded frame allocation (client + server), finite positive timeout bounds, scoped `EINTR` retry, `FD_SETSIZE` resilience & unbuffered writes:** Client-side `SidecarTransport`, `PipelinedExchange`, `CircuitBreakerTransport`, and `SidecarEndpointConfig` reject non-finite, `<= 0.0`, or `> 86_400.0` timeouts/cooldowns (backed by AnTT-verified `PipelinedExchange::timeoutBudgetNs`), `maxBatchCalls < 1`, and `maxResponseBytes`/`maxBatchResponseBytes < 512`. `SidecarTransport::connect()` sets `@stream_set_write_buffer($stream, 0)` (removing redundant per-RPC `@fflush()`), sets `$this->timeoutDirty = true` before tightening timeouts, and installs a single scoped `set_error_handler()`/`finally` per `exchange()` (detecting `EINTR` via `'Interrupted system call'`, `[4]`, `errno=4`, and `EINTR`). `PipelinedExchange::run()` installs one scoped error handler per batch, handles `EINTR` on `stream_select()`/`fwrite()`/`fread()`, switches to a bounded non-blocking polling fallback if a socket descriptor exceeds `FD_SETSIZE` (`1024`), fast-fails with `'closed'` once aborted writes have drained all replies to already-sent frames, and bounds write coalescing via AnTT-verified `remainingCoalesceBytes()` / `coalescedWriteLength()`. Server-side response serialization enforces `--max-frame-response-bytes` (default `16 MiB`, floor `MIN_MAX_RESPONSE_BYTES = 512` via AnTT-verified `effective_max_response_bytes` and `bounded_frame_remaining_capacity`) with 3-tier `BoundedFrameWriter` fallback (closing cleanly on Tier-3 empty-id `RESPONSE_TOO_LARGE` matching PHP `REQUEST_REJECTION_CODES`).
- **Half-closed / RST / trailing-bytes `STREAM_PEEK` readiness probe & idempotent-only retry (`SidecarTransport`, `CircuitBreakerTransport`):** Before reusing a cached persistent stream, `SidecarTransport::connect(&$reused)` verifies `unread_bytes === 0` AND executes a non-blocking `stream_socket_recvfrom($stream, 1, STREAM_PEEK)` + `!feof($stream)` readiness probe (eliminating `stream_select()`'s `FD_SETSIZE = 1024` limit and per-probe error handler churn). Healthy idle sockets return `false` (`EAGAIN`) with `feof() === false`; peer FIN (`''`), trailing garbage (non-empty string), or TCP RST (`false` + `feof() === true`) disconnect and open a fresh socket with `$reused = false` so non-idempotent POST RPCs never trip `CircuitBreakerTransport`. Automatic reconnect-and-retry after a mid-flight disconnect stays disabled by default (`$idempotent = false`).
- **Process-wide fanout job budget & Tokio fairness (`examples/async-fanout`):** `--max-inflight-jobs` (default `500000`, clamped to `1..=10,000,000` via AnTT-verified `clamp_max_inflight_jobs`) bounds concurrent jobs across all connections (`tokio::sync::Semaphore`). `delay_ms` is validated before permit acquisition, spawn/join loops yield periodically via `tokio::task::yield_now().await`, and the mid-wait RSS sampler runs under an RAII `AbortOnDrop` guard.
- **Bounded connection semaphore, idle timeout, fail-safe signal registration & global watch-based graceful shutdown:** `--max-connections` (default `256`, bounded `1..=65_535` via `MAX_CONNECTIONS` and AnTT-verified `effective_max_connections`, preventing `Semaphore::new()` panics) bounds simultaneous clients; `--idle-timeout-ms` (default `60000`) closes idle sockets; `--worker-threads` (default `2`) sets the Tokio worker count. On shutdown, the server broadcasts a single shared `watch::channel::<Option<tokio::time::Instant>>(None)` global drain deadline (waking idle connections, aborting incomplete partial lines, and bounding in-flight dispatch + flushes under one global deadline); a dropped `watch::Sender` (`Err(_)`) is handled identically to shutdown with zero CPU busy-spin.
- **Atomic `0600` Unix socket creation, hardened `O_NOFOLLOW`/`fchmod` sibling `flock()`, async liveness probe & lock-protected cleanup (`rust/sidecar/src/server.rs`):** `UnixSocketBindLock::acquire` opens `<socket>.lock` with `O_NOFOLLOW | O_CLOEXEC`, verifies `is_file()` and `meta.uid() == geteuid()`, enforces `0600` directly on the open fd via `libc::fchmod`, and acquires `flock(LOCK_EX | LOCK_NB)`. `bind_private_unix_socket()` sets `umask(0o177)` under `UMASK_LOCK` around `UnixListener::bind()` and fails closed if `meta.uid() != geteuid()` or `(meta.mode() & 0o777) != 0o600` (eliminating path-based `chmod(2)` symlink TOCTOU). `SocketFileGuard::drop()` acquires `UnixSocketBindLock::acquire(&self.path)` before verifying `(st_dev, st_ino)` and unlinking (failing closed if another server holds the bind lock), eliminating the `stat` → `unlink` live-socket TOCTOU race.
- **Laravel Octane single-tenant persistent reuse + multi-tenant sandbox isolation (both `'default'` and named sidecars), sibling flush safety & POSIX `fork()` lifecycle management:** `SidecarManager` resolves per-request Octane sandbox containers (`$container !== $this->app`) against `$container` first (preserving fail-closed rejection if a sidecar is removed in sandbox config) and compares the resolved `SidecarEndpointConfig` against root via constant-time `SidecarEndpointConfig::equals()`. When the sandbox config matches root, `SidecarManager::connection()` delegates to root (`$this->connection($name, $this->app)`) so single-tenant Octane requests reuse persistent sockets and shared `CircuitBreakerTransport` state across requests without per-request reconnects or breaker resets. When a sandbox overrides any endpoint/token/timeout/limit/breaker field (or defines a tenant-only sidecar), it stays strictly isolated in `WeakMap<Application, array>` without mutating root `$this->configs`, `$this->transports`, or root default singletons, and is disconnected cleanly on `RequestTerminated`. `RustBridgeServiceProvider` routes sandbox resolutions of `SidecarTransportInterface` / `SidecarPipelineInterface` through root `SidecarManager::connection('default', $app)`, deduplicates `SidecarManager` and `BridgeManager` instances on Octane `RequestTerminated`, `TaskTerminated`, and `TickTerminated`, guards shutdown resolution with `$app->isShared($abstract)`, and disconnects all root and sandbox transports on `WorkerStopping`. `BridgeManager::flushResolvedModules(?Application $sandbox)` ALWAYS calls `disconnectSandbox($sandbox)` whenever an explicit `$sandbox` is provided (never escalating to `disconnectAllSandboxes()` and dropping sibling sandboxes mid-flight), `BridgeManager::module($name, ?Application $app)` isolates sandbox container resolutions, and `SidecarTransport` guards persistent sockets with `$streamOwnerPid` across POSIX `fork()`.
- **Formal verification (`docs/formal/*.tla` & AnTT Polyglot):** Exhaustively verified with TLA+ / TLC across 4 coupled state-machine models (**47 domain safety invariants** + `TypeOK`, **46/46 buggy counterexamples** verified exit 12, **0 violations** on all 4 fixed configs):
  - `SidecarPipeline.tla` (`fixed.cfg`: 234,771 states / 44,341 distinct, depth 6, 0 errors; 25/25 `buggy-*.cfg` exit 12)
  - `ClientConnectionPool.tla` (`client-pool-fixed.cfg`, `MAX_STEPS = 12`: 26,966 states / 10,432 distinct, depth 13, 0 errors; 10/10 `client-pool-buggy-*.cfg` exit 12, including Octane named & default cross-tenant sandbox poisoning, sibling sandbox flush races, matching-config root breaker reuse, and tenant-override delegation isolation)
  - `UnixSocketBind.tla` (`unix-bind-fixed.cfg`, `MAX_STEPS = 12`: 282 states / 175 distinct, depth 13, 0 errors; 5/5 `unix-bind-buggy-*.cfg` exit 12, including split non-atomic `GuardStatSocket` + `GuardUnlinkSocket` unlocked-drop TOCTOU)
  - `SidecarFramingDrain.tla` (`framing-drain-fixed.cfg`, `MAX_STEPS = 12`: 2,531 states / 1,150 distinct, depth 13, 0 errors; 6/6 `framing-drain-buggy-*.cfg` exit 12, including `RawValue` CR/LF frame injection and slow first-RPC pre-auth drop)
  - AnTT Polyglot: **62 proofs** (22 contracts including `clamp_max_variants_limit`, `clamp_total_output_pixels_limit`, `clamp_max_inflight_jobs`, and `clamp_concurrency`, 40 arithmetic overflow/underflow guards, 0 refused, 0 errors) across Rust and PHP.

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
