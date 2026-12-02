# `ext-php-rs` Native Extensions vs Tokio Sidecar Modules

> If this document disagrees with [AGENTS.md](../AGENTS.md), `AGENTS.md` is authoritative.

`laravel-rust-bridge` intentionally supports **two** Rust execution models behind one unified Laravel API (`RustBridge`). Picking the right model before you write code determines your latency, memory footprint, crash safety, and deployment simplicity.

---

## 1. The 30-Second Mental Model

### Native Extension (`ext-php-rs`) — Runs **Inside** PHP

An `ext-php-rs` crate compiles into a shared library (`.so` on Linux, `.dylib` on macOS) that PHP loads directly into the Zend Engine (`extension=my_ext.so`), just like `ext-gd` or `ext-redis`.

- **No network, no socket, no JSON encoding:** PHP passes raw strings/bytes directly into Rust via C FFI (`BinarySlice<'_, u8>`).
- **Sub-millisecond call overhead:** Measured at **`+55 µs`** (`0.055 ms`) vs calling Rust directly.
- **Tied to the PHP worker lifecycle:** Runs synchronously on the current PHP-FPM or Horizon worker thread and shares that worker's process memory.

### Tokio Sidecar Module (`laravel_rust_bridge_sidecar`) — Runs **Beside** PHP

A Tokio sidecar is a standalone long-lived Rust binary managed by systemd or Supervisor next to PHP-FPM and Horizon. PHP sends typed NDJSON RPC v1 requests over a persistent Unix domain socket (`0600`) or loopback TCP connection.

- **Persistent async runtime:** One multi-threaded Tokio runtime stays alive across thousands of short-lived PHP requests — keeping HTTP/gRPC connection pools, TLS sessions, and caches warm.
- **Massive concurrency:** Handles tens or hundreds of thousands of simultaneous async I/O operations without blocking PHP workers.
- **Strong process isolation:** A sidecar crash or memory spike never terminates PHP-FPM, and upgrades require zero PHP rebuilds or `ZEND_MODULE_API` matching.

```mermaid
flowchart LR
    subgraph PhpProcess["PHP-FPM / Horizon / CLI Worker Process (PHP 8.2 - 8.6)"]
        Caller["Controller or Horizon Job"]
        Contract["Typed PHP Interface (Laravel DI)"]
        NativeExt["ext-php-rs .so / .dylib (Direct C FFI, ~55 us)"]
        Fallback["Pure PHP Fallback (auto mode)"]
        Transport["SidecarTransportInterface (Persistent Socket + Circuit Breaker)"]

        Caller --> Contract
        Contract -->|"In-Process Path"| NativeExt
        Contract -.->|"Fallback if missing"| Fallback
        Contract -->|"Out-of-Process Path"| Transport
    end

    subgraph RustProcess["Standalone Tokio Sidecar Process (OS-Isolated)"]
        Server["laravel_rust_bridge_sidecar (Auth + Bounded NDJSON v1)"]
        Registry["ModuleRegistry (SidecarModule plugins)"]
        Tokio["Multi-Threaded Tokio Runtime (Pooled HTTP / 100k Tasks)"]

        Server --> Registry
        Registry --> Tokio
    end

    Transport -->|"Unix Socket 0600 or Loopback TCP"| Server
```

---

## 2. How Each Request Flows (Sequence Diagrams)

### Path A: In-Process `ext-php-rs` Call & Automatic Fallback

```mermaid
sequenceDiagram
    autonumber
    participant Caller as Controller / Horizon Job
    participant Bridge as BridgeManager
    participant Reg as NativeExtensionRegistry
    participant Ext as ext-php-rs (.so / .dylib)
    participant PHP as Pure PHP Fallback

    Caller->>Bridge: Resolve ImageVariantGenerator
    Bridge->>Reg: inspect(NativeExtensionSpec)
    Note right of Reg: Cached once per process (loaded, symbols, ABI version)

    alt Extension loaded & ABI matches
        Reg-->>Bridge: compatible = true
        Bridge-->>Caller: NativeImageVariantGenerator
        Caller->>Ext: generateWebpVariants(rawBytes, [768, 960, 1536])
        Note right of Ext: Zero-IPC BinarySlice, catch_unwind guard, 1x decode + 2-worker pool
        Ext-->>Caller: ImageVariantBatch (~55 us FFI delta)
    else Missing or ABI mismatch in auto mode
        Reg-->>Bridge: compatible = false
        Bridge--)Caller: Dispatch NativeFallbackTriggered (once)
        Bridge-->>Caller: GdImageVariantGenerator
        Caller->>PHP: generateWebpVariants(rawBytes, [768, 960, 1536])
        PHP-->>Caller: ImageVariantBatch (php-gd)
    else Missing or ABI mismatch in native mode
        Reg-->>Bridge: compatible = false
        Bridge-->>Caller: Throw NativeExtensionException (PHP version + ABI detail)
    end
```

### Path B: Out-of-Process Tokio Sidecar Call

```mermaid
sequenceDiagram
    autonumber
    participant Caller as Controller / Horizon Job
    participant Mgr as SidecarManager
    participant CB as CircuitBreakerTransport
    participant Sock as SidecarTransport (Persistent)
    participant Daemon as laravel_rust_bridge_sidecar
    participant Mod as SidecarModule (e.g. laravel-http)

    Caller->>Mgr: Resolve ConcurrentHttpClient
    Mgr-->>Caller: Client wrapping CircuitBreakerTransport
    Caller->>CB: sendBatch(requests, maxConcurrency)

    alt Circuit is open (recent socket outages)
        CB-->>Caller: Fast-fail SidecarTransportException
    else Circuit closed or half-open
        CB->>Sock: call("laravel-http", "send_batch", payload)
        Sock->>Daemon: NDJSON Frame + Auth Token (Unix 0600 / TCP)
        Daemon->>Daemon: AuthGuard constant-time check (3-fail cutoff)
        Daemon->>Mod: handle("send_batch", payload)
        Note right of Mod: OutboundHttpPolicy + SafeDnsResolver + laravel-rust 0.1.4 pool
        Mod-->>Daemon: Typed JSON response
        Daemon-->>Sock: NDJSON Reply
        Sock-->>CB: Decoded array
        CB-->>Caller: HttpBatchResult (readonly DTO)
    end
```

---

## 3. Side-by-Side Comparison

| Dimension | Native Extension (`ext-php-rs`) | Tokio Sidecar (`SidecarModule`) |
| --- | --- | --- |
| **Where code executes** | Inside PHP-FPM / CLI / Horizon process | Separate long-lived Rust daemon process |
| **Call transport** | Direct Zend Engine C FFI (zero IPC) | Persistent Unix socket (`0600`) or loopback TCP (NDJSON RPC v1) |
| **Measured call overhead** | **~55 µs** (`+0.055 ms`, measured 2026-12-02) | **~0.2–1.5 ms** IPC + JSON framing |
| **Large binary payloads (MBs)** | **Excellent** (`BinarySlice` zero-IPC bytes) | Poor over JSON (base64 + copy overhead; pass file paths instead) |
| **Best workload** | Synchronous CPU-bound transforms on bytes or text | Async I/O, connection pools, high concurrency, streaming, `laravel-rust` |
| **Tokio / async crates** | Awkward (creating a runtime per PHP request is slow; global runtimes complicate `fork()`) | **Native fit** — one multi-threaded Tokio runtime stays warm permanently |
| **Connection pooling across PHP requests** | Lost per worker or complex to share safely across PHP-FPM `fork()` | **Shared natively** across all PHP-FPM and Horizon workers |
| **Crash blast radius** | Buggy unsafe C code or unguarded panic can crash the PHP worker (wrap every entry in `catch_unwind`) | Isolated — PHP receives `SidecarTransportException` (and `CircuitBreakerTransport` fails fast) |
| **PHP version coupling** | Compile once per PHP minor (`ext-php-rs 0.16.5` supports PHP `8.2`–`8.6`) | **Zero PHP coupling** — upgrade PHP `8.2` → `8.4` → `8.5` without recompiling Rust |
| **Automatic pure-PHP fallback** | Built in (`auto` / `native` / `php` + `NativeFallbackTriggered` event) | Optional (implement fallback in your PHP service or catch `SidecarTransportException`) |
| **Deployment model** | Install `.so` + `phpenmod` + restart PHP-FPM & Horizon | Run binary under systemd / Supervisor / Kubernetes sidecar container |
| **Bridge registration API** | `RustBridge::registerNativeModule(new NativeModuleDefinition(...))` | `RustBridge::registerSidecar(...)` + `RustBridge::registerSidecarModule(new SidecarModuleDefinition(...))` |
| **Reference examples** | `examples/image-variants/` (`laravel_rust_image_variants`) | `examples/laravel-http/`, `examples/async-fanout/` |

---

## 4. Quick Decision Guide

```mermaid
flowchart TD
    Start["New Rust Crate Integration"]
    Q1{"Requires Tokio, async I/O, persistent pools, or laravel-rust?"}
    Q2{"Processes multi-MB binary buffers or needs <0.5 ms FFI latency?"}
    Q3{"Need strict crash isolation or zero PHP-version ABI coupling?"}
    Sidecar["Pick Tokio Sidecar (SidecarModule + laravel_rust_bridge_sidecar)"]
    Native["Pick Native Extension (ext-php-rs + NativeModuleDefinition)"]

    Start --> Q1
    Q1 -->|Yes| Sidecar
    Q1 -->|No| Q2
    Q2 -->|Yes| Native
    Q2 -->|No| Q3
    Q3 -->|Yes| Sidecar
    Q3 -->|No| Native
```

### Real-World Workload Mapping

| Laravel Use Case | Recommended Model | Why | Example Rust Crates |
| --- | --- | --- | --- |
| Resize/encode screenshots & thumbnails (`WebP`/`AVIF`) | **`ext-php-rs`** | Multi-MiB byte buffers + CPU/SIMD work; zero IPC copy | `image`, `fast_image_resize`, `libwebp-sys` |
| Markdown rendering & HTML sanitization | **`ext-php-rs`** | Synchronous string transform, microsecond call latency | `pulldown-cmark`, `ammonia`, `lol_html` |
| High-speed CSV / JSON / XML / Parquet parsing | **`ext-php-rs`** | Pure CPU parsing with direct memory access | `csv`, `simd-json`, `quick-xml` |
| Fast hashing, signing, encryption, compression | **`ext-php-rs`** | Pure CPU transforms on raw bytes | `blake3`, `argon2`, `zstd`, `brotli` |
| PDF text extraction / barcode / QR generation | **`ext-php-rs`** | Synchronous CPU processing on bytes | `lopdf`, `qrcode`, `rxing` |
| Batched concurrent outbound HTTP (`laravel-rust`) | **Tokio Sidecar** | Persistent TLS/HTTP2 pools + async concurrency + SSRF resolver | `laravel-rust` (`laravel-rust-client`) |
| Webhook fan-out / 10k–100k concurrent I/O waits | **Tokio Sidecar** | Lightweight Tokio tasks (`368 B/job` vs `17.4 KB/job` PHP Fibers) | `tokio`, `reqwest`, `bridge-async-fanout` |
| gRPC / Protobuf microservice client | **Tokio Sidecar** | Long-lived HTTP/2 channels across PHP requests | `tonic`, `prost` |
| Full-text or vector search engine index | **Tokio Sidecar** | Keeps memory-mapped indexes and caches warm across requests | `tantivy`, `qdrant-client`, `hnsw` |
| LLM / AI streaming & concurrent embedding batches | **Tokio Sidecar** | Long-lived HTTPS pools, rate-limit semaphores, async retries | `tokio`, `reqwest`, `eventsource-stream` |
| Untrusted C-library parsing (e.g., complex video/PDF) | **Tokio Sidecar** | Process isolation protects PHP-FPM workers from segfaults | `ffmpeg`, `pdfium` |

---

## 5. Measured Performance Reality (2026-12-02)

Measured uncontended on macOS `arm64`, PHP `8.4.24`, Rust `1.99.1 --release` (full data in [benchmarks.md](benchmarks.md)):

### Native `ext-php-rs` (`examples/image-variants`, `1920x1080` PNG → `[768, 960, 1536]` WebP)

Each preset was run with its own paired PHP GD baseline (`results-latest.json` and `results-effort2.json`):

| Run & Path | Mean Wall | p95 Wall | CPU / Iter | Gain & FFI Overhead |
| --- | ---: | ---: | ---: | --- |
| Run A: Pure PHP GD baseline (`effort = 4` run) | `131.21 ms` | `137.19 ms` | `130.77 ms` | Run A baseline |
| **Run A: PHP → `ext-php-rs` (`effort = 4`)** | **`57.79 ms`** | **`58.42 ms`** | **`94.72 ms`** | **`2.27x` vs Run A GD** (`-0.23 ms` noise vs direct Rust) |
| Run B: Pure PHP GD baseline (`effort = 2` run) | `146.23 ms` | `290.09 ms` | `136.82 ms` | Run B baseline |
| **Run B: PHP → `ext-php-rs` (`effort = 2`)** | **`35.51 ms`** | **`35.93 ms`** | **`57.68 ms`** | **`4.12x` vs Run B GD (`3.70x` vs Run A GD)**, **`+0.055 ms` (55 µs)** FFI delta |

### Tokio Sidecar (`examples/async-fanout` & `examples/laravel-http`)

| Workload | Pure PHP | PHP → Tokio Sidecar | Gain |
| --- | --- | --- | --- |
| `100,000 × 1s` concurrent I/O waits | `10,000` PHP 8.4 Fibers = `168 MB` (`17,406 B/job`) | **`100,000` tasks in `1,079.3 ms`, `48.34 MB` RSS (`368 B/job`)** | **`47.3x` smaller memory per job** |
| `200 × 100ms` concurrent HTTP calls | PHP `curl_multi`: `138.9 ms` wall, `10.50 ms` PHP CPU | **`laravel-rust =0.1.4`: `112.8 ms` wall, `1.19 ms` PHP CPU** | **`1.23x` faster wall, `8.8x` less PHP CPU** |

---

## 6. Same Bridge, Two Registrations (Side-by-Side Code)

Both models expose a normal typed PHP interface in Laravel's container. Controllers and Horizon jobs never care which transport runs underneath.

### Registering a Native `ext-php-rs` Module

```php
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;

RustBridge::registerNativeModule(new NativeModuleDefinition(
    name: 'image-variants',
    extension: NativeExtensionSpec::forExtension(
        extensionName: 'laravel_rust_image_variants',
        expectedAbiVersion: 1,
        requiredFunctions: ['laravel_rust_image_variants_generate_webp_variants'],
    ),
    nativeFactory: fn (Application $app, NativeExtensionDetector $detector) => new NativeImageVariantGenerator($detector),
    fallbackFactory: fn (Application $app) => new GdImageVariantGenerator(),
    contract: ImageVariantGenerator::class,
    package: 'examples/image-variants',
));
```

### Registering a Tokio Sidecar Module

```php
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;

// Optional: point this module at its own dedicated sidecar daemon.
RustBridge::registerSidecar('http-worker', new SidecarEndpointConfig(
    endpoint: 'unix:///run/laravel-rust-bridge/http-sidecar.sock',
    authToken: config('services.rust_http.token'),
    circuitBreakerEnabled: true,
));

RustBridge::registerSidecarModule(new SidecarModuleDefinition(
    name: 'laravel-http',
    factory: fn (Application $app, SidecarTransportInterface $transport) => new LaravelRustHttpClient($transport),
    contract: ConcurrentHttpClient::class,
    sidecarConnection: 'http-worker', // or 'default'
    package: 'examples/laravel-http',
));
```

---

## 7. Combining Both Models in One Horizon Job

Because both modules resolve as typed PHP services, you can chain them naturally inside a single Laravel job — async I/O in the Tokio sidecar, CPU work in the native extension:

```mermaid
flowchart LR
    Job["Horizon Job (FetchAndOptimizeScreenshotsJob)"]
    Sidecar["Tokio Sidecar (laravel-rust =0.1.4 HTTP Pool)"]
    Native["ext-php-rs (Single-Decode WebP Pool)"]
    Disk["Laravel Storage / S3"]

    Job -->|"1. Fetch URLs concurrently"| Sidecar
    Sidecar -->|"2. Raw PNG bytes"| Job
    Job -->|"3. Generate 768 / 960 / 1536 WebP"| Native
    Native -->|"4. Encoded WebP batch"| Disk
```

```php
final class FetchAndOptimizeScreenshotsJob implements ShouldQueue
{
    public function handle(
        ConcurrentHttpClient $http,       // Tokio sidecar (laravel-rust =0.1.4)
        ImageVariantGenerator $variants,  // Native ext-php-rs (or PHP GD fallback)
    ): void {
        $batch = $http->sendBatch([
            HttpBatchRequest::get('hero', 'https://cdn.example.com/hero.png'),
            HttpBatchRequest::get('pricing', 'https://cdn.example.com/pricing.png'),
        ], maxConcurrency: 4);

        foreach ($batch->responses as $key => $response) {
            if ($response->successful()) {
                $webpBatch = $variants->generateWebpVariants($response->body, [768, 960, 1536]);
                // Save $webpBatch->variants to disk/S3...
            }
        }
    }
}
```

---

## 8. Common Pitfalls to Avoid

1. **Never spawn a new Tokio runtime on every `ext-php-rs` call.** Thread pool startup destroys latency and breaks PHP-FPM `fork()` safety. Move async crates to a Tokio sidecar instead.
2. **Never let a Rust panic cross the `ext-php-rs` FFI boundary.** Unwinding across C ABI terminates the entire PHP worker process (`SIGABRT`). Always wrap every `#[php_function]` in `std::panic::catch_unwind`.
3. **Never send multi-megabyte raw binary files through JSON sidecar payloads.** Base64 inflates size by ~33% and copies memory several times. Use `ext-php-rs` for raw byte processing, or pass shared local file paths / object keys to a sidecar.
4. **Never expose a sidecar on a non-loopback TCP interface without authentication.** `laravel_rust_bridge_sidecar` refuses non-loopback TCP binds unless `--auth-token-env` is configured. Prefer Unix domain sockets (`0600`) on the same host.
5. **Always keep pure Rust logic in a separate `rust/core` crate.** Keep `ext-php-rs` bindings and sidecar RPC glue thin so you can unit-test and benchmark your Rust core directly without PHP.
