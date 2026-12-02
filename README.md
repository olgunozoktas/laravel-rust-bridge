# Laravel Rust Bridge

Connect **Laravel 13** and **PHP 8.4** applications to independent Rust extensions and long-lived Rust Tokio sidecar daemons — including first-party **Laravel for Rust** (`laravel-rust`) crates — without rewriting your application in Rust.

`src/` contains **only the bridge core** (no image, HTTP, or domain code). Separate Rust extensions and third-party Composer packages plug into the bridge through `RustBridge`, and Laravel callers inject typed PHP interfaces directly from the service container.

---

## Architecture: Pure Bridge Core + Pluggable Rust Extensions

```text
Laravel 13 Application (Controllers, Services, Horizon Jobs)
  │
  └── olgunozoktas/laravel-rust-bridge (src/ + rust/sidecar/ reusable server library)
        ├── Native Extension Platform (ext-php-rs + ABI checks + auto PHP fallback)
        │     ├── examples/image-variants   (standalone ext: liblaravel_rust_image_variants)
        │     └── your-vendor/your-ext      (any third-party ext-php-rs package)
        │
        └── Tokio Sidecar Platform (NDJSON RPC v1, auth, circuit breaker, named connections)
              ├── examples/laravel-http     (standalone sidecar: laravel-rust-http-sidecar)
              ├── examples/async-fanout     (standalone sidecar: laravel-rust-async-fanout-sidecar)
              └── your-vendor/your-sidecar  (any third-party Rust daemon)
```

### Two Execution Models Supported by the Bridge

| Model | Best For | Bridge Primitives | Safety & Resilience |
| --- | --- | --- | --- |
| **In-Process Native Extension (`ext-php-rs`)** | Synchronous, CPU-bound transforms on bytes or data (images, Markdown/HTML, PDF/CSV, hashing, compression) | `NativeExtensionSpec`, `NativeExtensionDetector`, `NativeExtensionRegistry`, `NativeModuleDefinition` | ABI compatibility check, `auto` / `native` / `php` backend selection, `NativeFallbackTriggered` event, `catch_unwind` FFI panic guidance |
| **Long-Lived Tokio Sidecar (`SidecarTransport`)** | Async I/O, connection pools, massive concurrency, and first-party `laravel-rust` crates | `SidecarTransportInterface`, `SidecarManager`, `SidecarEndpointConfig`, `SidecarModuleDefinition`, reusable `laravel_rust_bridge_sidecar` Rust library | Persistent NDJSON RPC v1 over Unix socket (`0600`) or TCP, constant-time auth with brute-force cutoff, fail-closed non-loopback bind guard, optional `CircuitBreakerTransport` |

---

## Standalone Reference Extensions (`examples/`)

Three independent Rust + Laravel extensions live under `examples/` to prove both execution models and show third-party authors how to integrate with `src/`:

| Example Extension | Execution Model | Rust Binary / Library | Laravel Provider | Guide |
| --- | --- | --- | --- | --- |
| **[examples/image-variants](examples/image-variants/README.md)** | In-process `ext-php-rs` + PHP GD fallback | `liblaravel_rust_image_variants.{so,dylib}` (`bridge-image-variants`) | `ImageVariantsServiceProvider` | Multi-width `[768, 960, 1536]` WebP generation + Horizon job |
| **[examples/laravel-http](examples/laravel-http/README.md)** | Standalone Tokio sidecar (`laravel-rust =0.1.4`) | `laravel-rust-http-sidecar` (`bridge-laravel-http`) | `LaravelHttpServiceProvider` | Concurrent batched HTTP with anti-DNS-rebinding SSRF protection |
| **[examples/async-fanout](examples/async-fanout/README.md)** | Standalone Tokio sidecar | `laravel-rust-async-fanout-sidecar` (`bridge-async-fanout`) | `AsyncFanoutServiceProvider` | 100,000 concurrent async tasks in ~1.08s and ~48 MB RSS |

See [example-app/](example-app/) for a complete Laravel 13 application that registers all three example extensions via `bootstrap/providers.php` and injects their typed interfaces into controllers and Horizon jobs.

---

## Installation

### 1. Install the Pure Bridge Package

```bash
composer require olgunozoktas/laravel-rust-bridge
```

`RustBridgeServiceProvider` and the `RustBridge` facade register automatically via Composer package discovery. Publish the configuration file to configure default native backend modes and sidecar endpoints:

```bash
php artisan vendor:publish --tag=rust-bridge-config
```

### 2. Register Your Own Rust Extension (No Fork Needed)

#### Native `ext-php-rs` Module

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

#### Named Standalone Tokio Sidecar Module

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

See [docs/building-a-third-party-package.md](docs/building-a-third-party-package.md) and [docs/protocol-v1.md](docs/protocol-v1.md) for the complete SDK and wire protocol reference.

---

## Building the Reference Extensions (Separate from Composer)

Composer installs PHP code only. Build the Rust workspace crates separately for your target host (Linux PHP 8.4 is the primary target; macOS development is also verified):

```bash
# Linux (PHP 8.4)
PHP=/usr/bin/php8.4 \
PHP_CONFIG=/usr/bin/php-config8.4 \
cargo build --release \
  -p laravel-rust-image-variants-ext \
  -p laravel-rust-http-sidecar \
  -p laravel-rust-async-fanout-sidecar

# macOS (Homebrew PHP 8.4 + Xcode Command Line Tools)
PHP=/opt/homebrew/bin/php \
PHP_CONFIG=/opt/homebrew/bin/php-config \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release \
  -p laravel-rust-image-variants-ext \
  -p laravel-rust-http-sidecar \
  -p laravel-rust-async-fanout-sidecar
```

See [docs/building-the-extension.md](docs/building-the-extension.md) for Linux `phpenmod`, `php8.4-fpm`, Horizon restart, and macOS setup instructions.

---

## Configuration, Diagnostics, and Security

### Pure Bridge Configuration (`config/rust_bridge.php`)

```php
return [
    'native' => [
        'backend' => env('RUST_BRIDGE_NATIVE_BACKEND', 'auto'), // auto | native | php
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
    ],
    'sidecars' => [
        // Register additional third-party sidecar daemons by name:
        // 'acme-search' => [
        //     'endpoint' => env('ACME_SEARCH_SIDECAR_ENDPOINT', 'unix:///run/acme-search.sock'),
        //     'auth_token' => env('ACME_SEARCH_SIDECAR_TOKEN'),
        // ],
    ],
];
```

- **`auto` (default):** Uses a module's native Rust extension when loaded and ABI-compatible; falls back to PHP and dispatches `NativeFallbackTriggered` once per extension otherwise.
- **`native`:** Requires the native extension and throws `NativeExtensionException` on missing or ABI-mismatched installs.
- **`php`:** Forces the module's PHP implementation.

### Runtime Status Command

Inspect default settings, named sidecars, and every registered Rust module (first-party examples or third-party packages):

```bash
php artisan rust-bridge:status
php artisan rust-bridge:status --no-probe
```

### Hardened Production Sidecar

Any sidecar built on `laravel_rust_bridge_sidecar` (including `laravel-rust-http-sidecar`) inherits constant-time auth with 3-attempt brute-force cutoff, fail-closed non-loopback TCP bind protection, `Debug`/`__debugInfo()` secret redaction, bounded NDJSON frame reads, connection semaphore, idle timeout, and atomic `0600` Unix sockets:

```bash
export RUST_BRIDGE_SIDECAR_TOKEN="replace-with-high-entropy-secret"

./target/release/laravel-rust-http-sidecar \
  --listen unix:///run/laravel-rust-bridge/http-sidecar.sock \
  --auth-token-env RUST_BRIDGE_SIDECAR_TOKEN \
  --block-private-networks \
  --allowed-hosts api.example.com,*.trusted.example
```

See [docs/architecture-and-security.md](docs/architecture-and-security.md).

---

## Benchmarks Across Reference Extensions

Measured uncontended on 2026-12-02 (macOS `arm64`, PHP `8.4.24`, Rust `1.99.1 --release`):

### 1. `examples/image-variants` (`1920x1080` PNG → `[768, 960, 1536]` WebP, 30 iterations)

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: |
| Pure PHP GD (fallback) | `131.205` | `130.574` | `137.186` | `130.767` |
| **PHP → `ext-php-rs` (`effort = 4`, strict GD parity)** | **`57.793`** | **`57.779`** | **`58.419`** | **`94.724`** |
| Direct Rust core (`effort = 4`) | `58.018` | `57.841` | `59.172` | `95.354` |
| **PHP → `ext-php-rs` (`effort = 2`, fast Horizon preset)** | **`35.512`** | **`35.517`** | **`35.928`** | **`57.677`** |
| Direct Rust core (`effort = 2`) | `35.458` | `35.386` | `36.297` | `57.731` |

- **`effort = 4`:** `2.27x` mean wall speedup (`2.35x` p95, `1.38x` CPU); FFI overhead vs direct Rust is within noise (`-0.23 ms`).
- **`effort = 2`:** `4.12x` mean wall speedup, `2.37x` CPU speedup, and **`+0.055 ms` (55 µs)** FFI overhead vs direct Rust.

### 2. `examples/async-fanout` (`100,000 × 1s` Concurrent Async Jobs)

| Runner | Jobs | Wall (ms) | CPU (ms) | Peak Mem (MB) | Bytes / Job |
| --- | ---: | ---: | ---: | ---: | ---: |
| PHP sequential (exact math) | `100,000` | `100,000,000` (`27h 46m 40s`) | n/a | n/a | n/a |
| PHP 8.4 Fibers | `10,000` | `1,055.5` | `157.2` | `168.00` | `17,406` |
| **PHP → Rust Tokio sidecar** | **`100,000`** | **`1,079.3`** | **`748.2`** | **`48.34`** | **`368`** |

### 3. `examples/laravel-http` (`200 × 100ms` Concurrent Requests via `laravel-rust =0.1.4`)

- **PHP `curl_multi` (`Http::pool` engine):** `138.9 ms` wall, `10.50 ms` PHP CPU.
- **PHP → `laravel-rust-http-sidecar`:** **`112.8 ms` wall (`1.23x` faster)**, **`1.19 ms` PHP CPU (`8.8x` less PHP CPU)**.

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
# Rust workspace tests
cargo test --release -p laravel-rust-bridge-sidecar -p bridge-image-variants -p bridge-async-fanout -p bridge-laravel-http

# Package Pest suite (pure bridge + reference examples, without and with native extension)
php vendor/bin/pest
php -d extension=./target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest

# Real Laravel 13 example application tests
cd example-app
php vendor/bin/pest
php -d extension=../target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest
```

### Out of Scope

ORM/Eloquent sharing, authentication guards, session sharing, and consuming serialized PHP queue payloads from Rust workers remain out of scope for `0.2.x`.

## Documentation

- [Building a Third-Party Laravel + Rust Package (No Fork Needed)](docs/building-a-third-party-package.md)
- [Sidecar NDJSON RPC Wire Protocol v1](docs/protocol-v1.md)
- [Integrating a Crate Inside This Workspace](docs/adding-a-crate.md)
- [Architecture, Design Patterns & Security](docs/architecture-and-security.md)
- [Architecture Decision Record (ADR 0001)](docs/adr/0001-dual-transport-and-laravel-rust-integration.md)
- [Building and Installing the Extensions & Sidecars](docs/building-the-extension.md)
- [Laravel Rust Ecosystem & Source Audit](docs/laravel-rust-ecosystem-audit.md)
- [Benchmark Report](docs/benchmarks.md)

## License

MIT — see [LICENSE](LICENSE).
