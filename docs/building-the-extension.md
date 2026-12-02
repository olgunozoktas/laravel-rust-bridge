# Building and Installing the Native Extension and Sidecar

Composer installs only the PHP package (`src/` and `config/rust_bridge.php`). You build and install the Rust native PHP extension (`laravel_rust_bridge`) and the optional Tokio sidecar binary (`laravel-rust-bridge-sidecar`) separately.

## Prerequisites

- **PHP 8.4** (NTS or ZTS headers matching the target PHP binary)
- **Rust toolchain `>= 1.99`** (required by `laravel-rust = "=0.1.4"` in the workspace; the pure image extension crate alone builds on Rust `>= 1.85` if compiled standalone)
- **libclang** (required by `bindgen` inside `ext-php-rs`)
- **C compiler** (`gcc` or `clang`) for compiling `libwebp-sys`

---

## Linux (PHP 8.4, Primary Production Target)

### 1. Install system build dependencies

On Debian / Ubuntu:

```bash
sudo apt-get update
sudo apt-get install -y php8.4-cli php8.4-dev clang libclang-dev build-essential pkg-config
```

### 2. Build the native PHP extension

```bash
PHP=/usr/bin/php8.4 \
PHP_CONFIG=/usr/bin/php-config8.4 \
cargo build --release -p laravel-rust-bridge-ext
```

This produces:

```text
target/release/liblaravel_rust_bridge.so
```

### 3. Install and enable the extension in PHP 8.4

Copy the shared library into PHP's extension directory and enable it:

```bash
EXT_DIR="$(php-config8.4 --extension-dir)"
sudo cp target/release/liblaravel_rust_bridge.so "${EXT_DIR}/laravel_rust_bridge.so"
echo "extension=laravel_rust_bridge.so" | sudo tee /etc/php/8.4/mods-available/laravel_rust_bridge.ini
sudo phpenmod -v 8.4 laravel_rust_bridge
```

Verify installation (CLI and PHP-FPM):

```bash
php8.4 -m | grep laravel_rust_bridge
php8.4 -r 'echo laravel_rust_bridge_version()." abi=".laravel_rust_bridge_abi_version()."\n";'
```

Restart `php8.4-fpm` and Horizon workers (`php artisan horizon:terminate`) after installing or upgrading the `.so`.

### 4. Build and run the long-lived Tokio sidecar

```bash
cargo build --release -p laravel-rust-bridge-sidecar
```

Run under systemd or Supervisor alongside your Laravel app:

```bash
./target/release/laravel-rust-bridge-sidecar \
  --listen tcp://127.0.0.1:7878 \
  --timeout-ms 30000 \
  --connect-timeout-ms 10000
```

You can also bind a Unix domain socket:

```bash
./target/release/laravel-rust-bridge-sidecar --listen unix:///run/laravel-rust-bridge/sidecar.sock
```

Match `RUST_BRIDGE_SIDECAR_ENDPOINT` in your application environment.

---

## macOS Development (Verified on Apple Silicon, PHP 8.4)

On macOS, Homebrew PHP 8.4 ships the PHP headers (`php-config`) and Xcode Command Line Tools provides `libclang.dylib`. `rust/ext/build.rs` automatically adds `-undefined dynamic_lookup` for `cdylib` linking on macOS.

### 1. Install prerequisites

```bash
brew install php@8.4
xcode-select --install
```

### 2. Build the native extension and sidecar

```bash
PHP=/opt/homebrew/bin/php \
PHP_CONFIG=/opt/homebrew/bin/php-config \
LIBCLANG_PATH=/Library/Developer/CommandLineTools/usr/lib \
cargo build --release -p laravel-rust-bridge-ext -p laravel-rust-bridge-sidecar
```

This produces:

- `target/release/liblaravel_rust_bridge.dylib`
- `target/release/laravel-rust-bridge-sidecar`

### 3. Test or enable the extension on macOS

Load the extension for a single PHP command without editing `php.ini`:

```bash
/opt/homebrew/bin/php \
  -d extension=./target/release/liblaravel_rust_bridge.dylib \
  -r 'echo laravel_rust_bridge_version()." abi=".laravel_rust_bridge_abi_version()."\n";'
```

To enable it permanently in Homebrew PHP 8.4, add `extension=/absolute/path/to/liblaravel_rust_bridge.dylib` to the `conf.d` directory printed by `php --ini`.

> **ABI note:** Ensure the PHP binary that runs Laravel matches the `ZEND_MODULE_API` version of `PHP_CONFIG` used during compilation (PHP 8.4 NTS uses API `20240924`).

---

## Backend Modes and Upgrade Safety

Set `RUST_BRIDGE_NATIVE_BACKEND` in `.env` (read by `config/rust_bridge.php`):

| Mode | Behaviour when extension is missing or ABI-incompatible |
| --- | --- |
| `auto` (default) | Falls back transparently to `GdImageVariantGenerator` |
| `native` | Throws `NativeExtensionException` with PHP version, ABI mismatch details, and rebuild command |
| `php` | Always uses `GdImageVariantGenerator`, even when the extension is loaded |
