# Example Extension: `image-variants` (Native `ext-php-rs` + PHP GD Fallback)

This standalone example demonstrates how an independent **in-process native Rust PHP 8.4 extension** (`laravel_rust_image_variants`) integrates with `olgunozoktas/laravel-rust-bridge` through `RustBridge::registerNativeModule()`.

## Layout

- `rust/core/` (`bridge-image-variants`): Pure-Rust single-decode multi-width WebP generator (`image`, `fast_image_resize`, `libwebp-sys`) with decompression-bomb limits (`ImageLimits`) and a bounded 2-worker pool.
- `rust/ext/` (`laravel-rust-image-variants-ext`): Thin `ext-php-rs` PHP 8.4 `cdylib` exporting `laravel_rust_image_variants_version`, `laravel_rust_image_variants_abi_version`, and `laravel_rust_image_variants_generate_webp_variants` wrapped in `catch_unwind`.
- `src/`: Typed PHP contract (`ImageVariantGenerator`), native adapter (`NativeImageVariantGenerator`), pure PHP GD fallback (`GdImageVariantGenerator`), decompression-bomb validator (`ImageInputValidator`), Horizon job (`GenerateScreenshotVariantsJob`), and `ImageVariantsServiceProvider`.

## Build the Native Extension

```bash
# Linux (PHP 8.4)
PHP=/usr/bin/php8.4 \
PHP_CONFIG=/usr/bin/php-config8.4 \
cargo build --release -p laravel-rust-image-variants-ext

# macOS (Homebrew PHP 8.4)
PHP=/opt/homebrew/bin/php \
PHP_CONFIG=/opt/homebrew/bin/php-config \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release -p laravel-rust-image-variants-ext
```

## Register in Laravel 13

Register `Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider::class` in `bootstrap/providers.php` (as shown in `examples/laravel-app/bootstrap/providers.php`), then inject `ImageVariantGenerator` anywhere in controllers or Horizon jobs:

```php
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;

$batch = app(ImageVariantGenerator::class)->generateWebpVariants($pngBytes, [768, 960, 1536], quality: 80);
```
