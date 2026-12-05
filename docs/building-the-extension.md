# Building and Installing the Native Extension and Sidecar

Composer installs only the pure PHP bridge core (`src/` and `config/rust_bridge.php`). You can either **download prebuilt binaries** (Linux `.so`, macOS `.dylib`, Windows `.dll`, and Tokio sidecar executables with `SHA256SUMS.txt`) directly from **[GitHub Releases](https://github.com/olgunozoktas/laravel-rust-bridge/releases/latest)** without installing Rust, or compile from source using the steps below.

## Prerequisites (Compiling from Source)

- **PHP 8.2, 8.3, 8.4, 8.5, or 8.6** (NTS or ZTS headers matching the target PHP binary; `ext-php-rs 0.16.5` supports `ZEND_MODULE_API` `20220829` through `20260924`)
- **Laravel 11, 12, or 13** (bridge package core supports `illuminate/support ^11.0|^12.0|^13.0`)
- **Rust toolchain `>= 1.99`** (`stable` on Linux/macOS; `nightly` + `rust-lld` on Windows for `ext-php-rs` `abi_vectorcall`)
- **libclang** (required only for `ext-php-rs` via `bindgen`: `libclang-dev` on Linux, Xcode CLT on macOS, LLVM `libclang.dll` on Windows; not needed for Tokio sidecars)
- **C compiler** (`gcc`, `clang`, or MSVC) for compiling `libwebp-sys`

### Supported PHP Versions & Zend Module APIs

| PHP Minor | `ZEND_MODULE_API` | Ubuntu/Debian Dev Package | Homebrew Formula | Sidecar Rebuild Needed? |
| --- | --- | --- | --- | --- |
| PHP 8.2 | `20220829` | `php8.2-dev` | `php@8.2` | No |
| PHP 8.3 | `20230831` | `php8.3-dev` | `php@8.3` | No |
| PHP 8.4 | `20240924` | `php8.4-dev` | `php@8.4` | No |
| PHP 8.5 | `20250925` | `php8.5-dev` | `php@8.5` / `php` | No |
| PHP 8.6 | `20260924` | `php8.6-dev` | `php` (dev) | No |

---

## Linux (PHP 8.2 – 8.6, Primary Production Target)

Set `PHP_VER` to match your server's installed PHP minor version (`8.2`, `8.3`, `8.4`, or `8.5`):

### 1. Install system build dependencies

On Debian / Ubuntu:

```bash
PHP_VER=8.4 # or 8.2, 8.3, 8.5
sudo apt-get update
sudo apt-get install -y "php${PHP_VER}-cli" "php${PHP_VER}-dev" clang libclang-dev build-essential pkg-config
```

### 2. Build the native PHP extension

```bash
PHP_VER=8.4 # or 8.2, 8.3, 8.5
PHP="/usr/bin/php${PHP_VER}" \
PHP_CONFIG="/usr/bin/php-config${PHP_VER}" \
cargo build --release -p laravel-rust-image-variants-ext
```

This produces:

```text
target/release/liblaravel_rust_image_variants.so
```

### 3. Install and enable the extension

Copy the shared library into PHP's extension directory and enable it:

```bash
PHP_VER=8.4 # or 8.2, 8.3, 8.5
EXT_DIR="$("php-config${PHP_VER}" --extension-dir)"
sudo cp target/release/liblaravel_rust_image_variants.so "${EXT_DIR}/laravel_rust_image_variants.so"
echo "extension=laravel_rust_image_variants.so" | sudo tee "/etc/php/${PHP_VER}/mods-available/laravel_rust_image_variants.ini"
sudo phpenmod -v "${PHP_VER}" laravel_rust_image_variants
```

Verify installation (CLI and PHP-FPM):

```bash
"php${PHP_VER}" -m | grep laravel_rust_image_variants
"php${PHP_VER}" -r 'echo laravel_rust_image_variants_version()." abi=".laravel_rust_image_variants_abi_version()."\n";'
```

Restart `"php${PHP_VER}-fpm"` and Horizon workers (`php artisan horizon:terminate`) after installing or upgrading the `.so`.

### 4. Build and run the standalone Tokio sidecar binaries

```bash
cargo build --release -p laravel-rust-http-sidecar -p laravel-rust-async-fanout-sidecar
```

Run under systemd or Supervisor alongside your Laravel app:

```bash
./target/release/laravel-rust-http-sidecar \
  --listen tcp://127.0.0.1:7878 \
  --timeout-ms 30000 \
  --connect-timeout-ms 10000
```

You can also bind a Unix domain socket. When PHP and the sidecar run on the same host, prefer it: it halves the round trip of a small call (`23.0 µs` to `11.9 µs`, [benchmarks.md §4](benchmarks.md#4-sidecar-round-trip-tcp-loopback-vs-unix-domain-socket)), and its `0600` mode lets only the sidecar's user connect.

```bash
./target/release/laravel-rust-http-sidecar --listen unix:///run/laravel-rust-bridge/http-sidecar.sock
```

The sidecar starts one Tokio worker thread for each CPU core. On a small host, set `TOKIO_WORKER_THREADS=2` in the sidecar's environment (systemd `Environment=`, Supervisor `environment=`) to use fewer threads and less memory.

Match `RUST_BRIDGE_SIDECAR_ENDPOINT` (or a named entry under `config/rust_bridge.php` `sidecars`) in your application environment.

---

## macOS Development (Verified on Apple Silicon, PHP 8.2 – 8.6)

On macOS, Homebrew PHP (`php@8.2`, `php@8.3`, `php@8.4`, `php@8.5`, or `php`) ships the PHP headers (`php-config`) and Xcode Command Line Tools provides `libclang.dylib`. `examples/image-variants/rust/ext/build.rs` automatically adds `-undefined dynamic_lookup` and watches `PHP` / `PHP_CONFIG` env vars so switching PHP versions triggers a clean rebuild.

### 1. Install prerequisites

```bash
brew install php@8.4   # or php@8.2, php@8.3, php@8.5
xcode-select --install
```

### 2. Build the reference extension and sidecars

```bash
# Point PHP and PHP_CONFIG to whichever Homebrew PHP version you target:
PHP_PREFIX="$(brew --prefix php@8.4)" # or php@8.2, php@8.3, php@8.5
PHP="${PHP_PREFIX}/bin/php" \
PHP_CONFIG="${PHP_PREFIX}/bin/php-config" \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release \
  -p laravel-rust-image-variants-ext \
  -p laravel-rust-http-sidecar \
  -p laravel-rust-async-fanout-sidecar
```

This produces:

- `target/release/liblaravel_rust_image_variants.dylib`
- `target/release/laravel-rust-http-sidecar`
- `target/release/laravel-rust-async-fanout-sidecar`

### 3. Test or enable the extension on macOS

Load the extension for a single PHP command without editing `php.ini`:

```bash
/opt/homebrew/bin/php \
  -d extension=./target/release/liblaravel_rust_image_variants.dylib \
  -r 'echo laravel_rust_image_variants_version()." abi=".laravel_rust_image_variants_abi_version()."\n";'
```

To enable it permanently in Homebrew PHP 8.4, add `extension=/absolute/path/to/liblaravel_rust_image_variants.dylib` to the `conf.d` directory printed by `php --ini`.

> **ABI note:** Ensure the PHP binary that runs Laravel matches the `ZEND_MODULE_API` version of `PHP_CONFIG` used during compilation (PHP 8.4 NTS uses API `20240924`).

---

## Backend Modes and Upgrade Safety

Set `RUST_BRIDGE_NATIVE_BACKEND` in `.env` (read by `config/rust_bridge.php`):

| Mode | Behaviour when extension is missing or ABI-incompatible |
| --- | --- |
| `auto` (default) | Falls back transparently to `GdImageVariantGenerator` |
| `native` | Throws `NativeExtensionException` with PHP version, ABI mismatch details, and rebuild command |
| `php` | Always uses `GdImageVariantGenerator`, even when the extension is loaded |
