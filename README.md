# <img src="assets/logos/laravel-rust-bridge.svg" width="36" height="36" alt="Laravel Rust Bridge" /> Laravel Rust Bridge

[![Latest Release](https://img.shields.io/github/v/release/olgunozoktas/laravel-rust-bridge.svg)](https://github.com/olgunozoktas/laravel-rust-bridge/releases/latest)
[![Packagist Version](https://img.shields.io/packagist/v/olgunozoktas/laravel-rust-bridge.svg)](https://packagist.org/packages/olgunozoktas/laravel-rust-bridge)
[![PHP 8.2–8.6](https://img.shields.io/badge/PHP-8.2%E2%80%938.6-777BB4.svg)](#php--laravel-compatibility)
[![Laravel 11 / 12 / 13](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-FF2D20.svg)](#php--laravel-compatibility)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

Use any Rust crate — including first-party **Laravel for Rust** (`laravel-rust`) crates — inside **Laravel 11 / 12 / 13** and **PHP 8.2 / 8.3 / 8.4 / 8.5 / 8.6** applications through typed PHP interfaces and Laravel dependency injection.

`src/` contains **only the pure bridge core** (no image, HTTP, or domain logic). Every Rust feature plugs in as an independent native extension or Tokio sidecar — including the standalone examples in [`examples/`](examples/).

**[Website](https://olgunozoktas.github.io/laravel-rust-bridge/)** · [Install](#install-via-composer) · [How it works](#architecture-at-a-glance) · [`ext-php-rs` vs Tokio Sidecar](#ext-php-rs-vs-tokio-sidecar) · [Examples](#standalone-examples-examples) · [Benchmarks](#benchmarks) · [Compatibility](#php--laravel-compatibility) · [Prebuilt Downloads](#download-prebuilt-binaries-linux-macos-windows) · [Requirements](#requirements) · [Documentation](docs/README.md)

---

## Install via Composer

```bash
composer require olgunozoktas/laravel-rust-bridge
php artisan vendor:publish --tag=rust-bridge-config
php artisan rust-bridge:status --no-probe
```

`RustBridgeServiceProvider` and the `RustBridge` facade auto-register via Composer package discovery.

---

## 30-Second Laravel Example (Horizon WebP Job + Safe PHP Fallback)

Adopt Rust one job at a time behind a normal PHP interface. If the native `.so` / `.dylib` / `.dll` is loaded, Rust runs in-process at `~55 µs` FFI overhead; if disabled or absent in `auto` mode, Laravel falls back transparently to pure PHP GD:

```php
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;

final class ScreenshotController
{
    public function store(Request $request, ImageVariantGenerator $variants)
    {
        $batch = $variants->generateWebpVariants(
            imageBytes: (string) $request->getContent(),
            widths: [768, 960, 1536],
            quality: 80,
        );

        return response()->json([
            'backend' => $batch->backend, // "native" (Rust) or "php-gd" (fallback)
            'sizes' => array_map(fn ($v) => [$v->width, $v->height, $v->sizeBytes], $batch->variants),
        ]);
    }
}
```

---

## Architecture at a Glance

```mermaid
flowchart LR
    App["Laravel App (Controllers, Services, Horizon Jobs)"]
    Bridge["Pure Bridge Core (RustBridge / BridgeManager)"]

    App -->|"Typed PHP Contract (DI)"| Bridge

    subgraph InProcess["Path A: In-Process Native Extension (ext-php-rs)"]
        Detector["NativeExtensionRegistry (Cached ABI Check)"]
        RustExt["Compiled Rust .so / .dylib (~55 us FFI, catch_unwind)"]
        PhpFallback["Pure PHP Fallback + NativeFallbackTriggered"]
        Detector -->|"Loaded & ABI Match"| RustExt
        Detector -->|"Missing & auto mode"| PhpFallback
    end

    subgraph OutOfProcess["Path B: Out-of-Process Tokio Sidecar (NDJSON RPC v1)"]
        SidecarMgr["SidecarManager (default + Named Connections)"]
        Breaker["CircuitBreakerTransport + Persistent Socket"]
        Daemon["Standalone Tokio Sidecar (laravel_rust_bridge_sidecar)"]
        SidecarMgr --> Breaker
        Breaker -->|"Unix 0600 or Loopback TCP"| Daemon
    end

    Bridge -->|"NativeModuleDefinition"| Detector
    Bridge -->|"SidecarModuleDefinition"| SidecarMgr
```

---

## `ext-php-rs` vs Tokio Sidecar

This bridge supports **two** Rust execution models behind one unified Laravel API (`RustBridge`). Understanding the difference takes 30 seconds:

- **Native Extension (`ext-php-rs`)** compiles to a `.so` / `.dylib` loaded **inside PHP** (like `ext-gd` or `ext-redis`). Calls pass raw bytes directly over C FFI (~55 µs overhead) with zero sockets or JSON encoding.
- **Tokio Sidecar (`laravel_rust_bridge_sidecar`)** runs as a **separate long-lived Rust daemon** beside PHP-FPM / Horizon over a persistent Unix socket (`0600`) or loopback TCP (NDJSON RPC v1). One Tokio runtime stays warm across thousands of PHP requests and works with **any PHP version (8.2–8.6) without recompiling**.

```mermaid
flowchart TD
    Start["Which Rust Transport Fits Your Crate?"]
    Q1{"Needs Tokio, async I/O, persistent pools, or laravel-rust?"}
    Q2{"Passes multi-MB raw bytes or needs <0.5 ms call overhead?"}
    Q3{"Need crash isolation or zero PHP-version ABI coupling?"}
    Sidecar["Use Tokio Sidecar (laravel_rust_bridge_sidecar)"]
    Native["Use Native Extension (ext-php-rs + optional PHP fallback)"]

    Start --> Q1
    Q1 -->|Yes| Sidecar
    Q1 -->|No| Q2
    Q2 -->|Yes| Native
    Q2 -->|No| Q3
    Q3 -->|Yes| Sidecar
    Q3 -->|No| Native
```

| | Native Extension (`ext-php-rs`) | Tokio Sidecar (`SidecarModule`) |
| --- | --- | --- |
| **Runs where** | Inside PHP-FPM / Horizon process | Separate long-lived Rust process |
| **Overhead** | **~55 µs** (`+0.055 ms`, zero IPC) | ~0.2–1.5 ms (Unix socket / TCP NDJSON) |
| **Best for** | CPU-bound transforms on bytes or strings (images, Markdown, HTML, CSV, PDF, hashing, compression) | Async I/O, connection pools, 10k–100k concurrent tasks, gRPC, streaming, first-party `laravel-rust` |
| **Large binary payloads** | **Fast** (`BinarySlice` zero-IPC bytes) | Avoid over JSON (pass file paths instead) |
| **Persistent pools across PHP requests** | Tied to each PHP worker | **Shared warm across all PHP workers** |
| **Crash isolation** | Wrap every entry in `catch_unwind` | **Process-isolated** + optional `CircuitBreakerTransport` |
| **PHP version coupling** | Compile per PHP minor (`ZEND_MODULE_API`) | **Zero coupling** — upgrade PHP independently |
| **Built-in PHP fallback** | Yes (`auto` / `native` / `php` modes) | Optional in your PHP service |
| **Examples in this repo** | [`examples/image-variants/`](examples/image-variants/README.md) | [`examples/laravel-http/`](examples/laravel-http/README.md), [`examples/async-fanout/`](examples/async-fanout/README.md) |

**Rule of thumb:**
1. Need **Tokio, async I/O, persistent connection pools, process isolation, or `laravel-rust`**? → **Tokio Sidecar**.
2. Running **synchronous CPU work on bytes/strings** or need **sub-millisecond FFI latency**? → **`ext-php-rs`**.
3. Need both? Combine them in the same Laravel controller or Horizon job — both inject as normal typed interfaces.

Read the complete deep dive, sequence diagrams, workload catalog, and pitfalls: **[`docs/ext-php-rs-vs-sidecar.md`](docs/ext-php-rs-vs-sidecar.md)**.

---

## Standalone Examples (`examples/`)

Everything outside the pure bridge core lives cleanly under `examples/`:

```text
laravel-rust-bridge/
├── src/                        # Pure Laravel <-> Rust bridge core only
├── config/rust_bridge.php      # Pure bridge config (native mode + sidecars)
├── rust/sidecar/               # Pure reusable Tokio RPC server library crate
├── docs/                       # Complete documentation hub (docs/README.md)
├── .claude/skills/             # Bundled AI agent skill for building extensions
├── benchmarks/                 # Reproducible PHP vs Rust benchmarks
└── examples/
    ├── image-variants/         # Standalone ext-php-rs WebP extension + PHP GD fallback
    ├── laravel-http/           # Standalone Tokio sidecar powered by laravel-rust =0.1.4
    └── async-fanout/           # Standalone Tokio sidecar (100,000 concurrent async jobs)
```

### Example 1: Horizon Job & Native `ext-php-rs` (`examples/image-variants`)

Run the same typed `ImageVariantGenerator` contract inside a queued Laravel Horizon job ([`examples/image-variants/src/Jobs/GenerateScreenshotVariantsJob.php`](examples/image-variants/src/Jobs/GenerateScreenshotVariantsJob.php)):

```php
use Olgun\RustBridge\Examples\ImageVariants\Jobs\GenerateScreenshotVariantsJob;

GenerateScreenshotVariantsJob::dispatch(
    sourcePath: 'screenshots/homepage.png',
    outputDirectory: 'screenshots/homepage/variants',
    disk: 'local',
    screenshotId: 'shot-42',
)->onQueue('media');
```

### Example 2: First-Party `laravel-rust =0.1.4` HTTP Sidecar (`examples/laravel-http`)

Start the long-lived sidecar once:

```bash
./target/release/laravel-rust-http-sidecar --listen tcp://127.0.0.1:7878
```

Inject `ConcurrentHttpClient` anywhere in Laravel:

```php
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;

final class CatalogAggregator
{
    public function __construct(private ConcurrentHttpClient $http) {}

    public function fetchDashboard(): array
    {
        $batch = $this->http->sendBatch([
            HttpBatchRequest::get('catalog', 'https://internal.service/catalog'),
            HttpBatchRequest::get('pricing', 'https://internal.service/pricing'),
            HttpBatchRequest::postJson('audit', 'https://internal.service/events', ['type' => 'view']),
        ], maxConcurrency: 8);

        return [
            'laravel_rust_version' => $batch->crateVersion, // "0.1.4"
            'catalog' => $batch->get('catalog')?->json(),
            'pricing' => $batch->get('pricing')?->json(),
        ];
    }
}
```

### Example 3: 100,000 Concurrent Async Tasks (`examples/async-fanout`)

```php
use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;

$report = app(ConcurrentTaskRunner::class)->runSimulatedIoJobs(count: 100_000, delayMs: 1000);
// ~1,079 ms wall, ~48.3 MB peak RSS (368 bytes/job)
```

---

## Build Your Own Rust Extension (No Fork Needed)

Ship an independent Composer package + Rust extension or sidecar and register it in your package's `ServiceProvider::boot()`.

### Plug in a Native `ext-php-rs` Extension

```php
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;

RustBridge::registerNativeModule(new NativeModuleDefinition(
    name: 'acme-markdown',
    extension: NativeExtensionSpec::forExtension(
        extensionName: 'acme_markdown',
        expectedAbiVersion: 1,
        requiredFunctions: ['acme_markdown_to_html'],
    ),
    nativeFactory: fn (Application $app, NativeExtensionDetector $detector) => new NativeMarkdownRenderer($detector),
    fallbackFactory: fn (Application $app) => new PhpMarkdownRenderer(),
    contract: MarkdownRenderer::class,
    package: 'acme/laravel-rust-markdown',
));
```

### Plug in a Dedicated Tokio Sidecar Daemon

```php
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;

RustBridge::registerSidecar('acme-search', new SidecarEndpointConfig(
    endpoint: 'unix:///run/acme-search.sock',
    authToken: config('acme_search.token'),
    circuitBreakerEnabled: true,
));

RustBridge::registerSidecarModule(new SidecarModuleDefinition(
    name: 'acme-search',
    factory: fn (Application $app, SidecarTransportInterface $transport) => new RustSearchClient($transport),
    contract: FullTextSearch::class,
    sidecarConnection: 'acme-search',
    package: 'acme/laravel-rust-search',
));
```

Full third-party authoring guide: **[`docs/building-a-third-party-package.md`](docs/building-a-third-party-package.md)** and **[`docs/protocol-v1.md`](docs/protocol-v1.md)**.

---

## Benchmarks (`v0.14.0`)

> **Latest release (`v0.14.0` — 2026-12-29):** Adds Octane sandbox-bound `SidecarTransport::class` wrapping in sandbox-scoped `CircuitBreakerTransport` under `circuit_breaker.enabled = true`, dynamic `Closure` `sidecarConnection` resolution in `SidecarModuleDefinition` & example service providers, fail-closed IANA Global Unicast (`2000::/3`) IPv6 SSRF allowlist, `HttpBatchItemResponse::fmt::Debug` `error_message` scrubbing, space+`/` & CRLF+`/` URL credential redaction (plus WHATWG control-char bypass fix), immediate pre-await `auth_token` & raw-frame scrubbing, `#[\SensitiveParameter]` & `SidecarReply::__debugInfo()`, CLI hardening (`--user-agent`, `--max-response-bytes > 0`, `--max-batch-timeout-ms`, `--max-response-headers-bytes`, dot-label allowlist validation), 63-bit `async-fanout` checksum safety, word-aligned `zeroize_slice` (**`7.93x` faster** at 4 MiB), single-pass CR/LF raw-frame dispatch, reusable static PHP error-handler closures (**`2.24x` faster**), and in-place opaque `RGBA8 → RGB8` screenshot compaction (**`1.52x` faster** vs pre-patch `effort = 4`). Verified with **48 TLA+ safety invariants** (`47/47` buggy counterexamples exit 12, `0` errors), **73 AnTT Polyglot proofs** (`0` refused), **184/184** Rust tests, and **264/264** PHP Pest tests with native `.so`. See [`CHANGELOG.md`](CHANGELOG.md).

### Summary (`v0.14.0` — Linux `x86_64`, PHP `8.3.6`, Rust `1.100.0 --release`, measured 2026-12-29)

| Workload | Baseline / Before | Laravel Rust Bridge (`v0.14.0`) | Measured Gain |
| --- | ---: | ---: | --- |
| **WebP `1920x1080` RGB → `[768, 960, 1536]` (`effort = 4`, GD parity)** | `650.41 ms` mean (`945.82 ms` p95) | **`163.26 ms` mean** (`185.90 ms` p95) | **`3.98x` faster** (`5.09x` p95) |
| **WebP `1920x1080` Opaque RGBA8 → `[768, 960, 1536]` (`effort = 4`)** | `260.41 ms` (`v0.13.0`) · `183.49 ms` (uncompacted A/B) | **`171.13 ms` mean** (`-25%` pixel RAM) | **`1.52x` vs `v0.13.0`** · **`1.07x` same-build A/B** |
| **WebP `1920x1080` RGB → `[768, 960, 1536]` (`effort = 2`, fast Horizon)** | `610.08 ms` mean (`1336.71 ms` p95) | **`87.82 ms` mean** (`105.55 ms` p95) | **`6.95x` faster** (`12.66x` p95) |
| **Sidecar `zeroize_slice` (`4 MiB` max frame buffer, Rust `--release`)** | `2,105.03 µs` (`1.99 GB/s`, byte loop) | **`265.50 µs` (`15.80 GB/s`, word-aligned)** | **`7.93x` faster** (`9.05x` p95) |
| **Sidecar `zeroize_slice` (`64 KiB` conn buffer, Rust `--release`)** | `28.15 µs` (`2.33 GB/s`, byte loop) | **`4.07 µs` (`16.11 GB/s`, word-aligned)** | **`6.92x` faster** (`10.11x` p95) |
| **PHP `SidecarTransport` error-handler hook (`100k` RPC cycles)** | `22.33 ms` (`0.223 µs/call`, per-RPC closure) | **`9.96 ms` (`0.100 µs/call`, static closure)** | **`2.24x` faster** (`0` per-RPC closure allocs) |
| **Async Fan-Out (`10,000 × 1s` concurrent jobs)** | `1,523.6 ms` · `168.00 MB` (PHP Fibers) | **`1,021.0 ms` · `5.75 MB` RSS** (Tokio) | **`1.49x` faster** · **`50.3x` smaller/job** (`346 B` vs `17,406 B`) |
| **Async Fan-Out (`100,000 × 1s` concurrent jobs)** | `27h 46m` sequential | **`1,201.9 ms` · `42.37 MB` RSS** (`384 B/job`) | **`83,200x` faster** than sequential |
| **Concurrent HTTP (`200 × 100ms`, `laravel-rust =0.1.4`)** | `1,167.0 ms` wall · `28.69 ms` PHP CPU (`curl_multi`) | **`189.6 ms` wall · `2.18 ms` PHP CPU** | **`6.16x` faster** · **`13.2x` less PHP CPU** |
| **Pooled HTTP (`5 × 100 × 50ms`, 500 calls)** | `356.8 ms` wall · `44.07 ms` PHP CPU (`curl_multi`) | **`330.4 ms` wall · `4.53 ms` PHP CPU** | **`1.08x` faster** · **`9.7x` less PHP CPU** |

```mermaid
xychart-beta
    title "WebP Variant Generation Latency (ms, lower is better) — v0.14.0 Linux x86_64"
    x-axis ["PHP GD (e4)", "RGBA v0.13 (e4)", "RGBA v0.14 (e4)", "RGB v0.14 (e4)", "PHP GD (e2)", "RGB v0.14 (e2)"]
    y-axis "Mean Wall Time (ms)" 0 --> 700
    bar [650.41, 260.41, 171.13, 163.26, 610.08, 87.82]
```

```mermaid
xychart-beta
    title "Wave 46 Hot-Path Microbenchmarks (lower is better) — v0.14.0 Linux x86_64"
    x-axis ["zeroize 4MiB (us/10) Before", "zeroize 4MiB (us/10) After", "zeroize 64KiB (us) Before", "zeroize 64KiB (us) After", "PHP Hook 100k (ms) Before", "PHP Hook 100k (ms) After"]
    y-axis "Latency (scaled units)" 0 --> 220
    bar [210.50, 26.55, 28.15, 4.07, 22.33, 9.96]
```

```mermaid
xychart-beta
    title "Sidecar Concurrency & HTTP Overhead (lower is better) — v0.14.0 Linux x86_64"
    x-axis ["Fibers 10k (MB)", "Tokio 10k (MB)", "Tokio 100k (MB)", "curl_multi 200 (ms/10)", "laravel-rust 200 (ms/10)"]
    y-axis "Memory (MB) / Wall Time (10ms units)" 0 --> 180
    bar [168.00, 5.75, 42.37, 116.70, 18.96]
```

### 1. Native `ext-php-rs` (`examples/image-variants`, `1920x1080` PNG → `[768, 960, 1536]` WebP)

Measured on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`, 15 iterations, warmup 3, 2026-12-29):

| Input & Tier | Mean wall (ms) | Median (ms) | p95 wall (ms) | Gain |
| --- | ---: | ---: | ---: | --- |
| **RGB PNG (`effort = 4`):** Pure PHP GD baseline | `650.41` | `595.78` | `945.82` | GD baseline |
| **RGB PNG (`effort = 4`):** PHP → `ext-php-rs` (`v0.14.0`) | **`163.26`** | **`159.09`** | **`185.90`** | **`3.98x` mean** (`5.09x` p95) |
| **Opaque RGBA8 PNG (`effort = 4`):** `v0.13.0` (no compaction) | `260.41` | `256.00` | `310.48` | Pre-patch RGBA baseline |
| **Opaque RGBA8 PNG (`effort = 4`):** `v0.14.0` (in-place `RGBA8→RGB8`) | **`171.13`** | **`166.64`** | **`201.63`** | **`1.52x` vs `v0.13.0`** · **`1.07x` same-build A/B** (`183.49 ms`) |
| **RGB PNG (`effort = 2`):** Pure PHP GD baseline | `610.08` | `530.60` | `1336.71` | GD baseline |
| **RGB PNG (`effort = 2`):** PHP → `ext-php-rs` (`v0.14.0`) | **`87.82`** | **`85.49`** | **`105.55`** | **`6.95x` mean** (`12.66x` p95) |

*(Reference macOS `arm64` uncontended measurement on PHP `8.4.24` / Rust `1.99.1 --release`, 30 iterations: `effort = 4` `57.793 ms` vs `131.205 ms` GD [`2.27x`]; `effort = 2` `35.512 ms` vs `146.227 ms` GD [`4.12x`], `+55 µs` FFI delta.)*

### 2. Wave 46 (`v0.14.0`) Hot-Path Microbenchmarks (Before vs After)

| Optimization | Before (`v0.13.0`) | After (`v0.14.0`) | Measured Gain |
| --- | ---: | ---: | --- |
| **`zeroize_slice` (`4 MiB` max frame buffer, 200 iters)** | `2,105.03 µs` (`1.99 GB/s`) | **`265.50 µs` (`15.80 GB/s`)** | **`7.93x` mean** · **`9.05x` p95** |
| **`zeroize_slice` (`64 KiB` conn buffer, 2,000 iters)** | `28.15 µs` (`2.33 GB/s`) | **`4.07 µs` (`16.11 GB/s`)** | **`6.92x` mean** · **`10.11x` p95** |
| **`SidecarTransport` error-handler hook (`100k` RPCs)** | `22.33 ms` (`0.223 µs/call`) | **`9.96 ms` (`0.100 µs/call`)** | **`2.24x` faster** · `0` per-RPC closures |
| **Persistent TCP `system.health` RTT (`20k` calls)** | `144.36 µs` mean | **`131.14 µs` mean** (`70.37 µs` Unix) | **`-9.2%` TCP RTT** |
| **Opaque `RGBA8 → RGB8` (`1920x1080`, `effort = 4`)** | `260.41 ms` (`183.49 ms` A/B) | **`171.13 ms`** (`-25%` pixel RAM) | **`1.52x` vs `v0.13.0`** · **`1.07x` A/B** |

### 3. Tokio Sidecar Concurrency (`examples/async-fanout`, `1s` Simulated I/O Jobs)

| Runner | Jobs | Wall (ms) | CPU (ms) | Peak Mem (MB) | Bytes / Job |
| --- | ---: | ---: | ---: | ---: | ---: |
| PHP sequential (exact math) | `100,000` | `100,000,000` (`27h 46m`) | n/a | n/a | n/a |
| PHP Fibers (`1k` / `10k`) | `10,000` | `1,523.6` | `826.3` | `168.00` | `17,406` |
| **PHP → Tokio sidecar (`10k`)** | **`10,000`** | **`1,021.0`** | **`24.4`** | **`5.75`** | **`346` (`50.3x` smaller)** |
| **PHP → Tokio sidecar (`100k`)** | **`100,000`** | **`1,201.9`** | **`256.2`** | **`42.37`** | **`384` (`45.3x` smaller)** |

### 4. First-Party `laravel-rust =0.1.4` HTTP (`examples/laravel-http`)

| Scenario | Requests | PHP `curl_multi` Wall / PHP CPU | `laravel-rust` Sidecar Wall / PHP CPU | Gain |
| --- | ---: | ---: | ---: | --- |
| `50 × 100ms` concurrent | `50` | `120.8 ms` / `6.85 ms` | `126.3 ms` / **`1.07 ms`** | **`6.4x` less PHP CPU** |
| `200 × 100ms` concurrent | `200` | `1,167.0 ms` / `28.69 ms` | **`189.6 ms`** / **`2.18 ms`** | **`6.16x` faster** · **`13.2x` less PHP CPU** |
| `5 × 100 × 50ms` pooled | `500` | `356.8 ms` / `44.07 ms` | **`330.4 ms`** / **`4.53 ms`** | **`1.08x` faster** · **`9.7x` less PHP CPU** |

Run the benchmarks yourself:

```bash
php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=4 --profile
php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=2 --profile
php benchmarks/run_sidecar_rtt_bench.php --iterations=20000 --warmup=2000
NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php
```

---

## PHP & Laravel Compatibility

The pure Composer package (`src/`) requires **PHP `^8.2`** and **Laravel `11 / 12 / 13`**.

| PHP Version | `ZEND_MODULE_API` | Laravel Versions | Bridge Core (`src/`) | Tokio Sidecars | Native `ext-php-rs` (`0.17.1`) |
| --- | --- | --- | --- | --- | --- |
| **PHP 8.2** | `20220829` | Laravel 11, 12 | Supported | Supported (no rebuild) | Supported (compile with `php8.2-dev`) |
| **PHP 8.3** | `20230831` | Laravel 11, 12 | Supported | Supported (no rebuild) | Supported (compile with `php8.3-dev`) |
| **PHP 8.4** | `20240924` | Laravel 11, 12, 13 | Supported & tested | Supported & benchmarked | Supported, tested & benchmarked |
| **PHP 8.5** | `20250925` | Laravel 12, 13 | Supported & lint-verified | Supported (no rebuild) | Supported (compile with `php8.5-dev`) |
| **PHP 8.6** | `20260924` | Future / dev | Supported & lint-verified | Supported (no rebuild) | Supported (compile with `php8.6-dev`) |

> **Why sidecars survive PHP upgrades untouched:** A Tokio sidecar communicates over NDJSON RPC v1 and never links against `libphp`. Upgrading PHP 8.2 → 8.4 → 8.5 requires zero sidecar changes. For `ext-php-rs` extensions, download the matching release binary or rebuild once per target PHP minor version with `PHP=/usr/bin/php8.X PHP_CONFIG=/usr/bin/php-config8.X cargo build --release`.

---

## Download Prebuilt Binaries (Linux, macOS, Windows)

Every tagged release (`v*`) builds, smoke-tests, checksums (`SHA256SUMS.txt`), and attaches ready-to-run binaries to **[GitHub Releases](https://github.com/olgunozoktas/laravel-rust-bridge/releases/latest)** via [`.github/workflows/release-binaries.yml`](.github/workflows/release-binaries.yml):

| Platform | Tokio Sidecars *(any PHP 8.2–8.6)* | Native `ext-php-rs` Extension (`examples/image-variants`) |
| --- | --- | --- |
| **Linux `x86_64`** | `laravel-rust-http-sidecar-linux-x86_64`<br>`laravel-rust-async-fanout-sidecar-linux-x86_64` | `liblaravel_rust_image_variants-linux-x86_64-php8.{2,3,4,5}-nts.so` |
| **Linux `arm64`** | `laravel-rust-http-sidecar-linux-arm64`<br>`laravel-rust-async-fanout-sidecar-linux-arm64` | `liblaravel_rust_image_variants-linux-arm64-php8.{2,3,4,5}-nts.so` |
| **macOS Apple Silicon (`arm64`)** | `laravel-rust-http-sidecar-macos-arm64`<br>`laravel-rust-async-fanout-sidecar-macos-arm64` | `liblaravel_rust_image_variants-macos-arm64-php8.{2,3,4,5}-nts.dylib` |
| **macOS Intel (`x86_64`)** | `laravel-rust-http-sidecar-macos-x86_64`<br>`laravel-rust-async-fanout-sidecar-macos-x86_64` | `liblaravel_rust_image_variants-macos-x86_64-php8.{2,3,4,5}-nts.dylib` |
| **Windows `x86_64` (NTS)** | `laravel-rust-http-sidecar-windows-x86_64.exe`<br>`laravel-rust-async-fanout-sidecar-windows-x86_64.exe` | `laravel_rust_image_variants-windows-x86_64-php8.{2,3,4}-nts.dll` |

Verify checksums and load a downloaded binary immediately:

```bash
# Verify SHA-256 checksum
sha256sum -c SHA256SUMS.txt --ignore-missing

# Load native extension for a single PHP command (or add `extension=/path/to/lib...` to php.ini)
php -d extension=/absolute/path/to/liblaravel_rust_image_variants-linux-x86_64-php8.4-nts.so artisan rust-bridge:status --no-probe

# Or run a prebuilt Tokio sidecar (no php.ini change needed)
chmod +x laravel-rust-http-sidecar-linux-x86_64
./laravel-rust-http-sidecar-linux-x86_64 --listen tcp://127.0.0.1:7878
```

---

## Requirements

You do **not** need Rust installed on your machine if you download prebuilt binaries from [GitHub Releases](https://github.com/olgunozoktas/laravel-rust-bridge/releases/latest).

| Use Case | Required on Your Machine |
| --- | --- |
| **PHP Bridge + Prebuilt Binaries** *(no compiling)* | **PHP `8.2–8.6`** (`ext-json`), **Composer `2.x`**, **Laravel `11 / 12 / 13`**. Optional: `ext-gd` (with WebP) only if you want the pure-PHP fallback in `examples/image-variants`. |
| **Compile Tokio Sidecars from Source** *(Linux, macOS, Windows)* | **Rust `1.99+`** (`rustup` / `cargo`, Rust 2024 edition). Zero PHP headers and zero `libclang` needed. |
| **Compile Native `ext-php-rs` Extensions (`.so` / `.dylib` / `.dll`) from Source** | **Linux:** Rust `1.99+`, `php8.x-dev` (`php-config`), `clang`, `libclang-dev`, `pkg-config`.<br>**macOS:** Rust `1.99+`, Homebrew `php` (`php-config`), Xcode Command Line Tools (`libclang`).<br>**Windows:** Rust `nightly` (for `abi_vectorcall`) + `rust-lld` linker, LLVM (`libclang.dll`), PHP `8.2–8.4` NTS (`ext-php-rs` downloads the matching PHP DevelPack automatically). |

---

## Building the Reference Extensions (Separate from Composer)

Composer installs PHP code only. Build the Rust workspace crates separately for your target host and PHP version (PHP `8.2`, `8.3`, `8.4`, `8.5`, or `8.6` on Linux or macOS):

```bash
# Linux — set PHP_VER to 8.2, 8.3, 8.4, or 8.5
PHP_VER=8.4
PHP="/usr/bin/php${PHP_VER}" \
PHP_CONFIG="/usr/bin/php-config${PHP_VER}" \
cargo build --release \
  -p laravel-rust-image-variants-ext \
  -p laravel-rust-http-sidecar \
  -p laravel-rust-async-fanout-sidecar

# macOS — Homebrew PHP (php@8.2, php@8.3, php@8.4, or php) + Xcode Command Line Tools
PHP=/opt/homebrew/bin/php \
PHP_CONFIG=/opt/homebrew/bin/php-config \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release \
  -p laravel-rust-image-variants-ext \
  -p laravel-rust-http-sidecar \
  -p laravel-rust-async-fanout-sidecar
```

Hardened production sidecar example (Unix socket `0600`, constant-time auth, anti-DNS-rebinding SSRF blocking):

```bash
export RUST_BRIDGE_SIDECAR_TOKEN="replace-with-high-entropy-secret"

./target/release/laravel-rust-http-sidecar \
  --listen unix:///run/laravel-rust-bridge/http-sidecar.sock \
  --auth-token-env RUST_BRIDGE_SIDECAR_TOKEN \
  --block-private-networks \
  --allowed-hosts api.example.com,*.trusted.example
```

Full Linux `phpenmod`, `php8.4-fpm`, Horizon restart, and macOS instructions: **[`docs/building-the-extension.md`](docs/building-the-extension.md)**.

---

## AI Agent Skill

This repository ships a dedicated agent skill at **[`.claude/skills/laravel-rust-bridge/SKILL.md`](.claude/skills/laravel-rust-bridge/SKILL.md)** with focused optimization and security references:

- [`.claude/skills/laravel-rust-bridge/SKILL.md`](.claude/skills/laravel-rust-bridge/SKILL.md): transport selection workflow (`ext-php-rs` vs Tokio sidecar), SOLID registration, and build/verification commands.
- [`.claude/skills/laravel-rust-bridge/references/ext-php-rs-optimization.md`](.claude/skills/laravel-rust-bridge/references/ext-php-rs-optimization.md): zero-copy `BinarySlice`/`Binary`, `catch_unwind` panic guards, bounded worker pools, thread-local buffer reuse, ABI versioning, and decompression-bomb limits.
- [`.claude/skills/laravel-rust-bridge/references/sidecar-optimization.md`](.claude/skills/laravel-rust-bridge/references/sidecar-optimization.md): embedding `laravel_rust_bridge_sidecar`, `SidecarModule`, persistent Unix sockets (`0600`), constant-time auth, `SafeDnsResolver` SSRF blocking, and `CircuitBreakerTransport`.

---

## Documentation (`/docs`)

Browse the complete index at **[`docs/README.md`](docs/README.md)**:

| Guide | Purpose |
| --- | --- |
| [`docs/ext-php-rs-vs-sidecar.md`](docs/ext-php-rs-vs-sidecar.md) | Detailed comparison of native `ext-php-rs` extensions vs Tokio sidecar modules |
| [`docs/building-the-extension.md`](docs/building-the-extension.md) | Linux PHP 8.4 & macOS compilation, installation, and daemon supervision |
| [`docs/building-a-third-party-package.md`](docs/building-a-third-party-package.md) | Ship your own Laravel + Rust Composer package without forking |
| [`docs/adding-a-crate.md`](docs/adding-a-crate.md) | Add a new standalone example crate inside this workspace |
| [`docs/protocol-v1.md`](docs/protocol-v1.md) | Sidecar NDJSON RPC Wire Protocol v1 specification |
| [`docs/architecture-and-security.md`](docs/architecture-and-security.md) | SOLID design patterns, performance architecture, and defense-in-depth security |
| [`docs/benchmarks.md`](docs/benchmarks.md) | Full methodology, hardware specs, and stage profiles |
| [`docs/adr/0001-dual-transport-and-laravel-rust-integration.md`](docs/adr/0001-dual-transport-and-laravel-rust-integration.md) | Architecture Decision Record for dual transport & `laravel-rust` |
| [`docs/laravel-rust-ecosystem-audit.md`](docs/laravel-rust-ecosystem-audit.md) | Verified public APIs and features of official `laravel-rust` crates |

---

## Verification & Tests

```bash
# Rust workspace tests
cargo test --release --workspace

# Package Pest suite (without and with native extension)
php vendor/bin/pest
php -d extension=./target/release/liblaravel_rust_image_variants.so vendor/bin/pest    # Linux
php -d extension=./target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest # macOS
```

Security invariants, Octane multi-tenant sandbox isolation & single-tenant root reuse, NDJSON framing, and Unix socket lifecycle are formally verified with TLA+ / TLC (`docs/formal/*.tla`: **47 domain safety invariants**, **46/46** buggy counterexamples, **0 errors** across all 4 fixed specs) and **62** AnTT Polyglot proofs (see [`docs/architecture-and-security.md`](docs/architecture-and-security.md)).

---

## More products by the same author

Other production web applications and developer tools maintained by the same author:

| Logo | Product | What it is |
| --- | --- | --- |
| <img src="assets/logos/main-app.svg" width="24" height="24" alt="Main App" /> | [**Main App**](https://main.app) | Curated multi-platform application directory (macOS, web, iOS, Windows) running Laravel + Livewire. |
| <img src="assets/logos/findutils.svg" width="24" height="24" alt="FindUtils" /> | [**FindUtils**](https://findutils.com) | 460+ free browser tools — converters, formatters, PDF tools, generators, and calculators with no signup and local-first browser processing. |
| <img src="assets/logos/emojifavicons.svg" width="24" height="24" alt="Emoji Favicons" /> | [**Emoji Favicons**](https://emojifavicons.com) | Turn any of 3,773 Unicode emojis into an edge-hosted SVG, PNG, or ICO favicon with one `<link>` tag and a documented API. |
| <img src="assets/logos/datavisitors.svg" width="24" height="24" alt="DataVisitors" /> | [**DataVisitors**](https://datavisitors.com) | Privacy-first software analytics for websites, apps, and servers — no cookies on visitors by default, tracking sources, behavior, and conversions. |

---

## License

MIT — see [LICENSE](LICENSE).
