# Laravel Rust Bridge

Use selected Rust crates — including official first-party **Laravel for Rust** (`laravel-rust`) components — directly from **Laravel 13** and **PHP 8.4** applications without rewriting your application in Rust.

Resolve typed PHP interfaces from the Laravel service container while the package handles native `ext-php-rs` execution, transparent PHP fallback, and long-lived Tokio sidecar transport.

## Architecture

One Composer package supports two Rust execution models behind standard Laravel contracts:

```text
Laravel 13 App (Controllers, Services, Horizon Jobs)
  │
  ├── ImageVariantGenerator (interface)
  │     ├── auto / native ──► ext-php-rs (rust/ext) ──► bridge-image-variants (pure Rust)
  │     └── php / fallback ─► GdImageVariantGenerator (pure PHP ext-gd)
  │
  ├── ConcurrentHttpClient (interface)
  │     └── LaravelRustHttpClient ──► SidecarTransport (NDJSON TCP/Unix)
  │                                      └── laravel-rust-bridge-sidecar (Tokio runtime)
  │                                            └── bridge-laravel-http ──► laravel-rust =0.1.4
  │                                                                        (laravel-rust-client =0.1.4)
  │
  └── ConcurrentTaskRunner (interface)
        └── TokioConcurrentTaskRunner ──► SidecarTransport (shared)
                                             └── bridge-async-fanout (100,000+ Tokio tasks)
```

### What Release v0.1.0 Proves

1. **First-party Laravel Rust integration (`ConcurrentHttpClient`):**
   - Pins **`laravel-rust = "=0.1.4"` (`default-features = false`)**, which re-exports **`laravel-rust-client = "=0.1.4"`** under `laravel::http::client` and `laravel::stream::StreamExt`.
   - Runs a long-lived Tokio runtime and pooled `laravel::http::client::Client` inside `laravel-rust-bridge-sidecar`.
   - Executes concurrent HTTP request batches against a local test server and returns typed `HttpBatchResult` / `HttpBatchResponse` DTOs to PHP.
   - See [ADR 0001](docs/adr/0001-dual-transport-and-laravel-rust-integration.md) and [Ecosystem Audit](docs/laravel-rust-ecosystem-audit.md) for why we pin `laravel-rust` (`default-features = false`) instead of `laravel-rust-client`'s `#[doc(hidden)]` internals.

2. **Native in-process performance integration (`ImageVariantGenerator`):**
   - Uses **`ext-php-rs = "0.16.5"`** for PHP 8.4 (with `catch_unwind` FFI panic guards) to accept screenshot bytes and generate **768px, 960px, and 1536px lossy WebP variants in a single call**.
   - Decodes the screenshot once inside the pure-Rust `bridge-image-variants` crate (`image = "0.25.10"`, `fast_image_resize = "6.2.0"`, `libwebp-sys = "0.9.6"`), completely separated from PHP FFI bindings.
   - Ships `GdImageVariantGenerator` as a pure PHP fallback with identical output dimensions, comparable quality settings, and identical decompression-bomb limits.

### Explicitly Out of Scope for v0.1.0

ORM/Eloquent sharing, authentication guards, session sharing, and consuming serialized PHP queue payloads from Rust workers are left for future releases.

---

## Installation

### 1. Install the Composer package

```bash
composer require olgunozoktas/laravel-rust-bridge
```

`RustBridgeServiceProvider` registers automatically via Composer package discovery. Publish the configuration file if you want to customize defaults:

```bash
php artisan vendor:publish --tag=rust-bridge-config
```

### 2. Build and install the native extension and sidecar (separate from Composer)

Composer only installs PHP code. Build the Rust binaries separately for your target host (PHP 8.4 on Linux is the primary target; macOS development is also verified):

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

See [docs/building-the-extension.md](docs/building-the-extension.md) for full Linux (`php8.4-dev`, `phpenmod`, `php8.4-fpm`, Horizon restart) and macOS installation commands.

---

## Configuration

`config/rust_bridge.php`:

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

- **`auto` (default):** Uses the native Rust extension when loaded and ABI-compatible; falls back cleanly to `GdImageVariantGenerator` otherwise.
- **`native`:** Requires the native extension and throws `NativeExtensionException` with clear installation or ABI mismatch diagnostics if missing or out of date.
- **`php`:** Forces the pure PHP GD backend.

---

## Laravel Usage

### Dependency Injection in a Controller or Service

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

### Existing-Style Laravel Horizon Job

Dispatch the bundled `GenerateScreenshotVariantsJob` (or inject `ImageVariantGenerator` into your own Horizon job as shown in `example-app/app/Jobs/ProcessProductScreenshotJob.php`):

```php
use Olgun\RustBridge\Jobs\GenerateScreenshotVariantsJob;

GenerateScreenshotVariantsJob::dispatch(
    sourcePath: 'screenshots/homepage.png',
    outputDirectory: 'screenshots/homepage/variants',
    disk: 'local',
    screenshotId: 'shot-42',
)->onQueue('media');
```

### Concurrent HTTP Requests via First-Party Laravel Rust

Start the long-lived Tokio sidecar once:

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

### Inspecting Runtime Status & Security Settings

Run the bundled Artisan command to inspect native extension ABI compatibility, image security limits, circuit breaker state, and live sidecar modules:

```bash
php artisan rust-bridge:status
php artisan rust-bridge:status --no-probe
```

You can also use the `RustBridge` facade (`Olgun\RustBridge\Facades\RustBridge`) or inject `BridgeManager` to select an explicit driver (`RustBridge::images('native')`), register a custom image driver (`RustBridge::extendImageDriver(...)`), or inspect diagnostics programmatically (`RustBridge::diagnostics()`).

### Production Security Hardening

Enable shared-secret authentication, SSRF protection, and the PHP circuit breaker in production:

```bash
export RUST_BRIDGE_SIDECAR_TOKEN="replace-with-high-entropy-secret"

./target/release/laravel-rust-bridge-sidecar \
  --listen unix:///run/laravel-rust-bridge/sidecar.sock \
  --auth-token-env RUST_BRIDGE_SIDECAR_TOKEN \
  --block-private-networks \
  --allowed-hosts api.example.com,*.trusted.example
```

See [docs/architecture-and-security.md](docs/architecture-and-security.md) for the full design pattern overview and security controls (decompression-bomb protection, SSRF DNS/redirect guards, bounded frame reading, Unix `0600` sockets, and circuit breaking).

### Massive Async Fan-Out (100,000 Concurrent 1-Second Jobs)

The package also includes `ConcurrentTaskRunner` (`bridge-async-fanout`) to demonstrate how a third Rust crate plugs into the shared `SidecarTransport` and runs 100,000 concurrent async waits in ~1.1s and ~44 MB RSS:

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

---

## Benchmark Summary

Measured uncontended on 2026-12-02 (macOS `arm64`, PHP `8.4.24`, Rust `1.99.1 --release`):

### 1. Image Variants (`1920x1080` PNG → `[768, 960, 1536]` WebP, quality `80`, 30 iterations)

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: |
| Pure PHP GD (fallback) | `131.205` | `130.574` | `137.186` | `130.767` |
| **PHP → `ext-php-rs` (`effort = 4`, strict GD parity)** | **`57.793`** | **`57.779`** | **`58.419`** | **`94.724`** |
| Direct Rust core (`effort = 4`) | `58.018` | `57.841` | `59.172` | `95.354` |
| **PHP → `ext-php-rs` (`effort = 2`, fast Horizon preset)** | **`35.512`** | **`35.517`** | **`35.928`** | **`57.677`** |
| Direct Rust core (`effort = 2`) | `35.458` | `35.386` | `36.297` | `57.731` |

- **Strict parity (`effort = 4`, identical to PHP GD):** **`2.27x` mean wall speedup**, **`2.35x` p95 speedup**, **`1.38x` CPU speedup**, with integration overhead vs direct Rust within measurement noise (`-0.226 ms` / `-0.39%`).
- **Fast preset (`effort = 2`, `+6.05%` WebP bytes):** **`4.12x` mean wall speedup** (`3.70x` vs GD's best `131.2 ms` mean), **`2.37x` CPU speedup**, and **`+0.055 ms` (`+0.15%`, 55 µs)** integration overhead vs direct Rust.

### 2. Massive Async Concurrency (100,000 Concurrent 1-Second Jobs)

| Runner | Jobs | Wall (ms) | CPU (ms) | Peak Mem (MB) | Bytes / Job |
| --- | ---: | ---: | ---: | ---: | ---: |
| PHP sequential (exact math) | `100,000` | `100,000,000` (`27h 46m 40s`) | n/a | n/a | n/a |
| PHP 8.4 Fibers | `10,000` | `1,055.5` | `157.2` | `168.00` | `17,406` |
| **PHP → Rust Tokio sidecar** | **`100,000`** | **`1,079.3`** | **`748.2`** | **`48.34`** | **`368`** |

### 3. Real Concurrent HTTP (`200 × 100ms` Local Async Server)

- **PHP `curl_multi` (`Http::pool` engine):** `138.9 ms` wall, `10.50 ms` PHP CPU.
- **PHP → `laravel-rust =0.1.4` sidecar:** **`112.8 ms` wall (`1.23x` faster)**, **`1.19 ms` PHP CPU (`8.8x` less PHP CPU)**.

Run both benchmarks yourself:

```bash
php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=4 --profile
php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=2 --profile
NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php
```

Full numbers and methodology: [docs/benchmarks.md](docs/benchmarks.md).

---

## Verification & Tests

```bash
# Rust core tests (image variants + laravel-rust concurrent HTTP client)
cargo test --release -p bridge-image-variants -p bridge-laravel-http

# Package Pest tests (fallback + native extension + sidecar end-to-end)
php vendor/bin/pest
php -d extension=./target/release/liblaravel_rust_bridge.dylib vendor/bin/pest

# Real Laravel 13 example application tests
cd example-app
php vendor/bin/pest
php -d extension=../target/release/liblaravel_rust_bridge.dylib vendor/bin/pest
```

## Documentation

- [Architecture, Design Patterns & Security](docs/architecture-and-security.md)
- [Architecture Decision Record (ADR 0001)](docs/adr/0001-dual-transport-and-laravel-rust-integration.md)
- [Building and Installing the Extension & Sidecar](docs/building-the-extension.md)
- [Integrating a Third Rust Crate](docs/adding-a-crate.md)
- [Laravel Rust Ecosystem & Source Audit](docs/laravel-rust-ecosystem-audit.md)
- [Benchmark Report](docs/benchmarks.md)

## License

MIT — see [LICENSE](LICENSE).
