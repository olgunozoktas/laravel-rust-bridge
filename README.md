# Laravel Rust Bridge

Run any Rust crate — including official first-party **Laravel for Rust** (`laravel-rust`) components — directly inside **Laravel 13** and **PHP 8.4** applications without rewriting your application in Rust.

Resolve typed PHP interfaces from the Laravel service container while the bridge handles native `ext-php-rs` FFI execution, transparent PHP fallback, and long-lived Tokio sidecar RPC.

> **This is a general-purpose Rust integration bridge, not a WebP-only package.**
> It ships with **three built-in reference modules** (first-party `laravel-rust` concurrent HTTP, 100k Tokio async task fan-out, and multi-width WebP generation) to prove both execution models end to end and give you copyable templates for your own crates.

---

## Two Execution Models in One Package

Choose the execution model that fits each Rust crate you integrate:

| Model | Best For | Example Crates | Transport & Safety |
| --- | --- | --- | --- |
| **In-Process Native Extension (`ext-php-rs`)** | Synchronous, CPU-bound transforms on bytes or data | Image/video (`image`, `fast_image_resize`), Markdown/HTML (`pulldown-cmark`, `ammonia`), PDF/CSV parsing, hashing (`blake3`), compression (`zstd`), full-text search | Zero-IPC Zend Engine FFI (~55 µs overhead), `catch_unwind` panic guard, ABI check, automatic PHP fallback (`auto` / `native` / `php`) |
| **Long-Lived Tokio Sidecar (`SidecarModule`)** | Async I/O, connection pools, massive concurrency, and first-party `laravel-rust` crates | `laravel-rust` (`laravel-rust-client`), async HTTP/gRPC, webhook fan-out, WebSockets, streaming clients, high-concurrency Tokio workers | Persistent NDJSON over Unix socket (`0600`) or TCP, shared `SidecarTransportInterface`, constant-time auth, anti-DNS-rebinding SSRF policy, optional circuit breaker |

```text
Laravel 13 Application (Controllers, Services, Horizon Jobs)
  │
  ├── In-Process Native Path (ext-php-rs + optional PHP fallback)
  │     ├── ImageVariantGenerator  [built-in example] ──► rust/ext ──► bridge-image-variants
  │     └── YourNativeContract     [your Rust crate]  ──► rust/ext ──► rust/core/<your-crate>
  │
  └── Long-Lived Tokio Sidecar Path (NDJSON over Unix socket / TCP)
        ├── ConcurrentHttpClient   [built-in example] ──► SidecarTransport ──► bridge-laravel-http (laravel-rust =0.1.4)
        ├── ConcurrentTaskRunner   [built-in example] ──► SidecarTransport ──► bridge-async-fanout (100k+ Tokio tasks)
        └── YourAsyncContract      [your Rust crate]  ──► SidecarTransport ──► SidecarModule plugin
```

---

## Integrate Any Rust Crate in 3 Steps

### Example A: Add an In-Process CPU Crate (`ext-php-rs`)

Suppose you want to call a Rust crate like `ammonia` (HTML sanitization), `pulldown-cmark` (Markdown), or `blake3` (hashing) from Laravel:

1. **Declare the crate** in root `Cargo.toml` and wrap it in a pure-Rust crate under `rust/core/<feature>/` (kept separate from PHP bindings for unit testing and benchmarking).
2. **Expose a thin `#[php_function]`** in `rust/ext/src/lib.rs`:

```rust
#[php_function]
pub fn laravel_rust_bridge_sanitize_html(raw_html: String) -> PhpResult<String> {
    std::panic::catch_unwind(|| bridge_html::sanitize(&raw_html))
        .map_err(|_| PhpException::from_message("PROCESSING_ERROR: panic in rust extension".to_owned()))
}
```

3. **Bind a typed PHP interface** in `RustBridgeServiceProvider` (with optional `auto` fallback to a PHP implementation via `NativeExtensionDetector`):

```php
interface HtmlSanitizer
{
    public function sanitize(string $html): string;
}
```

### Example B: Add an Async Crate to the Tokio Sidecar (`SidecarModule`)

Suppose you want to integrate another `laravel-rust` crate or an async Rust client that keeps pooled connections alive across PHP requests:

1. **Implement `SidecarModule`** in `rust/sidecar/src/modules/<module>.rs` and register it in `rust/sidecar/src/main.rs`:

```rust
let registry = Arc::new(
    ModuleRegistry::new(auth, security_summary)
        .register(LaravelHttpModule::new(http))
        .register(AsyncFanoutModule)
        .register(MyAsyncModule::new()), // auto-advertised by system.health
);
```

2. **Call it from a typed PHP service** using `SidecarTransportInterface` (automatically inheriting constant-time auth tokens, timeouts, and optional circuit breaking):

```php
final class MyRustService implements MyAsyncContract
{
    public function __construct(private SidecarTransportInterface $transport) {}

    public function run(array $input): array
    {
        return $this->transport->call('my-module', 'run', $input);
    }
}
```

See [docs/adding-a-crate.md](docs/adding-a-crate.md) for the complete file-by-file integration guide.

---

## Built-In Reference Modules (Examples Included in v0.1.0)

The package ships with three working modules so you can test both transports immediately or use them directly in production.

### Example 1: Concurrent HTTP Batching via First-Party `laravel-rust` (Tokio Sidecar)

Uses pinned **`laravel-rust = "=0.1.4"` (`default-features = false`)**, which re-exports **`laravel-rust-client = "=0.1.4"`**, running inside a persistent Tokio runtime with connection pooling and optional anti-DNS-rebinding SSRF protection.

Start the sidecar once:

```bash
./target/release/laravel-rust-bridge-sidecar --listen tcp://127.0.0.1:7878
```

Inject `ConcurrentHttpClient` anywhere in Laravel:

```php
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Data\HttpBatchRequest;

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

### Example 2: 100,000 Concurrent Async Tasks (Tokio Sidecar Plugin)

`ConcurrentTaskRunner` (`bridge-async-fanout`) shows how a second async crate plugs into the exact same `SidecarTransport` and executes 100,000 concurrent 1-second I/O waits in ~1.08s and ~48 MB RSS:

```php
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;

final class ConcurrencyDemoController
{
    public function run(ConcurrentTaskRunner $runner)
    {
        $report = $runner->runSimulatedIoJobs(count: 100_000, delayMs: 1000);

        return response()->json([
            'completed_jobs' => $report->completedJobs,
            'wall_ms' => $report->wallMs,
            'rss_peak_mb' => $report->rssPeakMb,
            'effective_speedup_x' => $report->effectiveSpeedupX,
        ]);
    }
}
```

### Example 3: Multi-Width WebP Variants & Horizon Job (Native `ext-php-rs` + PHP GD Fallback)

`ImageVariantGenerator` demonstrates a CPU-bound native module (`image = "0.25.10"`, `fast_image_resize = "6.2.0"`, `libwebp-sys = "0.9.6"`) that decodes screenshot bytes once and generates `[768, 960, 1536]` WebP variants in one FFI call, with automatic fallback to `GdImageVariantGenerator` when the extension is absent.

**Controller DI usage:**

```php
use Illuminate\Http\Request;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;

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
            'backend' => $batch->backend, // "native" or "php-gd"
            'sizes' => array_map(fn ($v) => [$v->width, $v->height, $v->sizeBytes], $batch->variants),
        ]);
    }
}
```

**Laravel Horizon job usage** (also see `example-app/app/Jobs/ProcessProductScreenshotJob.php`):

```php
use Olgun\RustBridge\Jobs\GenerateScreenshotVariantsJob;

GenerateScreenshotVariantsJob::dispatch(
    sourcePath: 'screenshots/homepage.png',
    outputDirectory: 'screenshots/homepage/variants',
    disk: 'local',
    screenshotId: 'shot-42',
)->onQueue('media');
```

---

## Installation

### 1. Install the Composer Package

```bash
composer require olgunozoktas/laravel-rust-bridge
```

`RustBridgeServiceProvider` and the `RustBridge` facade register automatically via Composer package discovery. Publish the config file to customize defaults:

```bash
php artisan vendor:publish --tag=rust-bridge-config
```

### 2. Build the Native Extension and Sidecar (Separate from Composer)

Composer installs PHP code only. Compile the Rust workspace separately for your host (Linux PHP 8.4 is the primary target; macOS development is also verified):

```bash
# Linux (PHP 8.4)
PHP=/usr/bin/php8.4 \
PHP_CONFIG=/usr/bin/php-config8.4 \
cargo build --release -p laravel-rust-bridge-ext -p laravel-rust-bridge-sidecar

# macOS (Homebrew PHP 8.4 + Xcode Command Line Tools)
PHP=/opt/homebrew/bin/php \
PHP_CONFIG=/opt/homebrew/bin/php-config \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release -p laravel-rust-bridge-ext -p laravel-rust-bridge-sidecar
```

See [docs/building-the-extension.md](docs/building-the-extension.md) for Linux `phpenmod`, `php8.4-fpm`, Horizon restart, and macOS setup instructions.

---

## Configuration, Diagnostics, and Security

### Key Configuration (`config/rust_bridge.php`)

```php
return [
    'native' => [
        'backend' => env('RUST_BRIDGE_NATIVE_BACKEND', 'auto'), // auto | native | php
        'extension' => 'laravel_rust_bridge',
        'expected_abi_version' => 1,
        'image_variants' => [
            'default_widths' => [768, 960, 1536],
            'default_quality' => 80,
            'default_effort' => (int) env('RUST_BRIDGE_WEBP_EFFORT', 4),
            'limits' => [
                'max_input_bytes' => (int) env('RUST_BRIDGE_MAX_IMAGE_BYTES', 33_554_432),
                'max_source_width' => (int) env('RUST_BRIDGE_MAX_IMAGE_WIDTH', 16_384),
                'max_source_height' => (int) env('RUST_BRIDGE_MAX_IMAGE_HEIGHT', 16_384),
                'max_source_pixels' => (int) env('RUST_BRIDGE_MAX_IMAGE_PIXELS', 40_000_000),
                'max_variants' => (int) env('RUST_BRIDGE_MAX_IMAGE_VARIANTS', 16),
            ],
        ],
    ],
    'sidecar' => [
        'endpoint' => env('RUST_BRIDGE_SIDECAR_ENDPOINT', 'tcp://127.0.0.1:7878'),
        'auth_token' => env('RUST_BRIDGE_SIDECAR_TOKEN'),
        'connect_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_CONNECT_TIMEOUT', 2.0),
        'read_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_READ_TIMEOUT', 30.0),
        'persistent' => (bool) env('RUST_BRIDGE_SIDECAR_PERSISTENT', true),
        'circuit_breaker' => [
            'enabled' => (bool) env('RUST_BRIDGE_CIRCUIT_BREAKER', false),
            'failure_threshold' => (int) env('RUST_BRIDGE_CIRCUIT_FAILURE_THRESHOLD', 5),
            'cooldown_seconds' => (float) env('RUST_BRIDGE_CIRCUIT_COOLDOWN_SECONDS', 10.0),
        ],
        'http' => [
            'default_max_concurrency' => (int) env('RUST_BRIDGE_HTTP_MAX_CONCURRENCY', 16),
        ],
    ],
];
```

- **`auto` (default):** Uses the native Rust extension when loaded and ABI-compatible; falls back to PHP and dispatches `NativeFallbackTriggered` once per process otherwise.
- **`native`:** Requires the native extension and throws `NativeExtensionException` on missing or ABI-mismatched installs.
- **`php`:** Forces the pure PHP implementation.

### Runtime Status & Manager API

Inspect native ABI status, limits, circuit breaker state, and live sidecar modules:

```bash
php artisan rust-bridge:status
php artisan rust-bridge:status --no-probe
```

Use `RustBridge` (`Olgun\RustBridge\Facades\RustBridge`) or inject `BridgeManager` to pick explicit drivers (`RustBridge::images('native')`), register custom drivers (`RustBridge::extendImageDriver(...)`), or inspect `RustBridge::diagnostics()`.

### Hardened Production Sidecar

```bash
export RUST_BRIDGE_SIDECAR_TOKEN="replace-with-high-entropy-secret"

./target/release/laravel-rust-bridge-sidecar \
  --listen unix:///run/laravel-rust-bridge/sidecar.sock \
  --auth-token-env RUST_BRIDGE_SIDECAR_TOKEN \
  --block-private-networks \
  --allowed-hosts api.example.com,*.trusted.example
```

Security controls include `catch_unwind` FFI panic guards, decompression-bomb pixel/byte limits across both PHP and Rust, anti-DNS-rebinding `SafeDnsResolver`, fail-closed non-loopback TCP bind protection, constant-time auth with per-connection brute-force cutoff, secret redaction in `Debug`/`__debugInfo()`, bounded NDJSON frame reads, atomic `0600` Unix sockets, and optional `CircuitBreakerTransport`. See [docs/architecture-and-security.md](docs/architecture-and-security.md).

---

## Benchmarks Across Both Execution Models

Measured uncontended on 2026-12-02 (macOS `arm64`, PHP `8.4.24`, Rust `1.99.1 --release`):

### 1. Native `ext-php-rs` Example (`1920x1080` PNG → `[768, 960, 1536]` WebP, 30 iterations)

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: |
| Pure PHP GD (fallback) | `131.205` | `130.574` | `137.186` | `130.767` |
| **PHP → `ext-php-rs` (`effort = 4`, strict GD parity)** | **`57.793`** | **`57.779`** | **`58.419`** | **`94.724`** |
| Direct Rust core (`effort = 4`) | `58.018` | `57.841` | `59.172` | `95.354` |
| **PHP → `ext-php-rs` (`effort = 2`, fast Horizon preset)** | **`35.512`** | **`35.517`** | **`35.928`** | **`57.677`** |
| Direct Rust core (`effort = 2`) | `35.458` | `35.386` | `36.297` | `57.731` |

- **`effort = 4`:** `2.27x` mean wall speedup (`2.35x` p95, `1.38x` CPU), FFI overhead vs direct Rust within noise (`-0.23 ms`).
- **`effort = 2`:** `4.12x` mean wall speedup (`3.70x` vs GD's `131.2 ms` run), `2.37x` CPU speedup, and **`+0.055 ms` (55 µs)** FFI overhead vs direct Rust.

### 2. Tokio Sidecar Concurrency Example (`100,000 × 1s` Async Jobs)

| Runner | Jobs | Wall (ms) | CPU (ms) | Peak Mem (MB) | Bytes / Job |
| --- | ---: | ---: | ---: | ---: | ---: |
| PHP sequential (exact math) | `100,000` | `100,000,000` (`27h 46m 40s`) | n/a | n/a | n/a |
| PHP 8.4 Fibers | `10,000` | `1,055.5` | `157.2` | `168.00` | `17,406` |
| **PHP → Rust Tokio sidecar** | **`100,000`** | **`1,079.3`** | **`748.2`** | **`48.34`** | **`368`** |

### 3. First-Party `laravel-rust =0.1.4` HTTP Example (`200 × 100ms` Concurrent Requests)

- **PHP `curl_multi` (`Http::pool` engine):** `138.9 ms` wall, `10.50 ms` PHP CPU.
- **PHP → `laravel-rust =0.1.4` sidecar:** **`112.8 ms` wall (`1.23x` faster)**, **`1.19 ms` PHP CPU (`8.8x` less PHP CPU)**.

Run the benchmarks yourself:

```bash
php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=4 --profile
php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=2 --profile
NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php
```

Full methodology and stage profiles: [docs/benchmarks.md](docs/benchmarks.md).

---

## Verification & Tests

```bash
# Rust workspace unit and loopback tests
cargo test --release -p bridge-image-variants -p bridge-async-fanout -p laravel-rust-bridge-sidecar -p bridge-laravel-http

# Package Pest suite (PHP fallback + native extension + sidecar end-to-end)
php vendor/bin/pest
php -d extension=./target/release/liblaravel_rust_bridge.dylib vendor/bin/pest

# Real Laravel 13 example application tests
cd example-app
php vendor/bin/pest
php -d extension=../target/release/liblaravel_rust_bridge.dylib vendor/bin/pest
```

### Out of Scope for v0.1.0

ORM/Eloquent sharing, authentication guards, session sharing, and consuming serialized PHP queue payloads from Rust workers are intentionally left for future releases.

## Documentation

- [Integrating Your Own Rust Crate](docs/adding-a-crate.md)
- [Architecture, Design Patterns & Security](docs/architecture-and-security.md)
- [Architecture Decision Record (ADR 0001)](docs/adr/0001-dual-transport-and-laravel-rust-integration.md)
- [Building and Installing the Extension & Sidecar](docs/building-the-extension.md)
- [Laravel Rust Ecosystem & Source Audit](docs/laravel-rust-ecosystem-audit.md)
- [Benchmark Report](docs/benchmarks.md)

## License

MIT — see [LICENSE](LICENSE).
