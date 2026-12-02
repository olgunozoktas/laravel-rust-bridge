# Example Laravel 13 Application (`examples/laravel-app`)

This is a real **Laravel 13** application that integrates the pure bridge package (`olgunozoktas/laravel-rust-bridge`) together with all three standalone reference extensions:

- `examples/image-variants` (`ImageVariantsServiceProvider` → `ImageVariantGenerator`)
- `examples/laravel-http` (`LaravelHttpServiceProvider` → `ConcurrentHttpClient`)
- `examples/async-fanout` (`AsyncFanoutServiceProvider` → `ConcurrentTaskRunner`)

## Key Files

- [bootstrap/providers.php](bootstrap/providers.php): registers the three standalone example providers alongside the auto-discovered `RustBridgeServiceProvider`.
- [app/Http/Controllers/ScreenshotController.php](app/Http/Controllers/ScreenshotController.php): injects `ImageVariantGenerator` to generate `[768, 960, 1536]` WebP variants (native `ext-php-rs` or automatic PHP GD fallback).
- [app/Http/Controllers/AggregationController.php](app/Http/Controllers/AggregationController.php): injects `ConcurrentHttpClient` to execute concurrent HTTP batches through `laravel-rust-http-sidecar`.
- [app/Jobs/ProcessProductScreenshotJob.php](app/Jobs/ProcessProductScreenshotJob.php): Horizon-style queued job consuming `ImageVariantGenerator` via DI.
- [tests/Feature/ExampleAppIntegrationTest.php](tests/Feature/ExampleAppIntegrationTest.php): end-to-end feature tests for auto-discovery, DI, fallback, native calls, Horizon job execution, sidecar HTTP, and empty `APP_KEY` hygiene.

## Quick Run

```bash
# Install dependencies (links root package via path repository "../..")
cd examples/laravel-app
composer install

# Inspect bridge + registered modules (with native extension loaded)
php -d extension=../../target/release/liblaravel_rust_image_variants.dylib artisan rust-bridge:status --no-probe

# Run Laravel 13 integration tests
php vendor/bin/pest tests/Feature/ExampleAppIntegrationTest.php
php -d extension=../../target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest tests/Feature/ExampleAppIntegrationTest.php
```
