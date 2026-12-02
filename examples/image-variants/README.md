# Example Extension: `image-variants` (Native `ext-php-rs` + PHP GD Fallback)

This standalone example demonstrates how an independent **in-process native Rust PHP extension** (`laravel_rust_image_variants`, supporting PHP `8.2–8.6` via `ext-php-rs 0.16.5`) integrates with `olgunozoktas/laravel-rust-bridge` through `RustBridge::registerNativeModule()`.

```mermaid
flowchart LR
    Input["Screenshot Bytes (PNG / JPEG)"]
    Limits["ImageLimits Header Guard (Size + Max Pixels)"]
    Decode["Single-Pass Zero-Copy Decode (1x)"]
    Pool["Bounded 2-Worker Pool + Thread-Local Scratch"]
    Out["768 + 960 + 1536 WebP Batch (Zero-Copy Writer)"]

    Input -->|"BinarySlice (FFI)"| Limits
    Limits --> Decode
    Decode --> Pool
    Pool --> Out
```

## Layout

- `rust/core/` (`bridge-image-variants`): Pure-Rust single-decode multi-width WebP generator (`image`, `fast_image_resize`, `libwebp-sys`) with decompression-bomb limits (`ImageLimits`) and a bounded 2-worker pool.
- `rust/ext/` (`laravel-rust-image-variants-ext`): Thin `ext-php-rs` PHP 8.4 `cdylib` exporting `laravel_rust_image_variants_version`, `laravel_rust_image_variants_abi_version`, and `laravel_rust_image_variants_generate_webp_variants` wrapped in `catch_unwind`.
- `src/`: Typed PHP contract (`ImageVariantGenerator`), native adapter (`NativeImageVariantGenerator`), pure PHP GD fallback (`GdImageVariantGenerator`), decompression-bomb validator (`ImageInputValidator`), Horizon job (`GenerateScreenshotVariantsJob`), and `ImageVariantsServiceProvider`.

## Build the Native Extension

```bash
# Linux (set PHP_VER to 8.2, 8.3, 8.4, or 8.5)
PHP_VER=8.4
PHP="/usr/bin/php${PHP_VER}" \
PHP_CONFIG="/usr/bin/php-config${PHP_VER}" \
cargo build --release -p laravel-rust-image-variants-ext

# macOS (Homebrew PHP 8.2–8.5)
PHP=/opt/homebrew/bin/php \
PHP_CONFIG=/opt/homebrew/bin/php-config \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release -p laravel-rust-image-variants-ext
```

## Register in Laravel (11 / 12 / 13)

Register `Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider::class` in `bootstrap/providers.php` (as shown in `examples/laravel-app/bootstrap/providers.php`), then inject `ImageVariantGenerator` anywhere in controllers or Horizon jobs:

```php
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;

$batch = app(ImageVariantGenerator::class)->generateWebpVariants($pngBytes, [768, 960, 1536], quality: 80);
```
