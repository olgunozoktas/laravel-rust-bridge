# Change Note: Image Pipeline Optimizations and 100k Concurrency / HTTP Benchmarks

- **Date:** 2026-12-02 22:01
- **Area:** back-end
- **Agent:** gemini

## What Changed

1. **Optimized `bridge-image-variants`, `rust/ext`, and PHP detector:**
   - Replaced `webp::Encoder`'s `use_argb = 1` path with direct `libwebp-sys` YUV420 import (`use_argb = 0`) and `WebPConfig.thread_level = 1`.
   - Added configurable `effort` (`0..=6`, default `4` matching PHP GD) across `bridge-image-variants`, `rust/ext`, and `ImageVariantGenerator`.
   - Added `thread_local!` `fast_image_resize::Resizer` reuse, largest-width-first scoped thread scheduling, `x86_64` `sse41` feature, and `profile_webp_variants(...)`.
   - Cached `NativeExtensionDetector::inspect()` per instance and removed duplicate PHP-side width validation in `NativeImageVariantGenerator`.

2. **Added third Rust module (`bridge-async-fanout` / `ConcurrentTaskRunner`) and concurrency benchmarks:**
   - Added `rust/core/async-fanout` to execute up to `250,000` concurrent Tokio async wait jobs with live RSS (`mach_task_basic_info` / `/proc/self/statm`) and CPU (`getrusage`) reporting.
   - Exposed `async-fanout.run_simulated_jobs` in `rust/sidecar/src/protocol.rs` and `Olgun\RustBridge\Contracts\ConcurrentTaskRunner` via `RustBridgeServiceProvider`.
   - Raised `MAX_ALLOWED_CONCURRENCY` in `bridge-laravel-http` and `LaravelRustHttpClient` from `128` to `1024`.
   - Added `--http-server`, `--effort`, and `--profile` modes to `rust/bench` and created `benchmarks/run_concurrency_bench.php`.

## Commands to Run

- Image benchmarks: `php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=4 --profile` and `--effort=2`
- Concurrency & HTTP benchmark: `NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php`
- Tests: `NO_PROXY=127.0.0.1,localhost php -d extension=./target/release/liblaravel_rust_bridge.dylib vendor/bin/pest`

## What It Must Never Do

- Never default `effort` away from `4` when comparing strict parity against PHP GD `imagewebp(..., $quality)`.
- Never spawn unbounded threads per variant beyond the caller's width list.
