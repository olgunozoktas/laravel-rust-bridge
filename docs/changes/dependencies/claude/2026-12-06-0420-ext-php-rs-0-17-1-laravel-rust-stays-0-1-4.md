# ext-php-rs 0.17.1; laravel-rust stays 0.1.4

Date: 2026-12-06 04:20 +0200. Agent: claude.

- **What changed:** the workspace `ext-php-rs` dependency moves from 0.16.5 to 0.17.1 (with `ext-php-rs-build` 0.2.2
  and `ext-php-rs-derive` 0.13.1). The 0.17.0 breaking changes cover `#[php_class]` types only; the image-variants
  extension exports functions, so no code changed. The docs that name the current version now say 0.17.1.
  `laravel-rust` stays at `=0.1.4`: `laravel-rust-http` 0.2.0 pins the pre-release `multer` `=4.0.0-rc.1`.
- **The command:** `cargo build --release -p laravel-rust-image-variants-ext`, then
  `php -d extension=./target/release/liblaravel_rust_image_variants.dylib -r 'var_dump(extension_loaded("laravel_rust_image_variants"));'`
  must print `bool(true)`.
- **When to run it:** after each `ext-php-rs` update.
- **What it must never do:** never move `laravel-rust` to a release that pins a pre-release dependency; never add a
  `#[php_class]` type with `Default` and no constructor without reading the 0.17.0 `#[php(no_constructor)]` change.
