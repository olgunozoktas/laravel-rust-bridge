# Benchmarks: Image Variants, 100,000 Concurrent Tasks, and Concurrent HTTP

All measurements below ran on macOS (`Darwin arm64`), PHP `8.4.24` (NTS, GD `2.3.3` with `libwebp`), and Rust `1.99.1` (`--release`, `opt-level = 3`, `lto = "thin"`, `codegen-units = 1`).

---

## 1. Three-Tier WebP Variant Benchmark (`ImageVariantGenerator`)

- **Fixture:** Deterministic `1920x1080` RGB PNG screenshot (`benchmarks/fixtures/screenshot-1920x1080.png`, `216,452` bytes)
- **Target widths:** `[768, 960, 1536]` → `768x432`, `960x540`, `1536x864` (verified identical across all three tiers)
- **Sample size:** `30` measured iterations after `5` warmup iterations

### Optimizations Applied (v0.1.0-opt vs Initial Build)

1. **Direct YUV420 `libwebp-sys` import (`use_argb = 0`):** Removed `webp` crate's `use_argb = 1` ARGB buffer copy and double color-space conversion for lossy WebP.
2. **Multi-threaded macroblock encoding (`WebPConfig.thread_level = 1`):** Parallelizes encoding inside the dominant `1536x864` variant without changing quality or bitstream format.
3. **Thread-local reusable `fast_image_resize::Resizer` + largest-width-first scheduling:** Avoids per-call resizer scratch allocations and starts `1536x864` immediately on the calling thread while `768` and `960` run in bounded `std::thread::scope` threads.
4. **Cached `NativeExtensionDetector::inspect()`:** Eliminates six redundant `extension_loaded`, `function_exists`, and FFI version probes on every call.
5. **Configurable `effort` (`0..=6`, default `4`):** Preserves strict parity with PHP GD's fixed `method = 4` by default while unlocking fast presets such as `effort = 2`, which PHP's `imagewebp()` cannot configure.

### Stage-by-Stage Breakdown (Single 1920×1080 Screenshot, Quality 80)

| Stage | PHP GD (ms) | Rust `effort = 4` (ms) | Rust `effort = 2` (ms) |
| --- | ---: | ---: | ---: |
| PNG decode (once) | `37.13` | `12.93` | `10.62` |
| Resize `768` + `960` + `1536` | `147.57` | `30.22` (`4.88x`) | `31.37` (`4.70x`) |
| WebP encode `768` + `960` + `1536` (sum) | `228.64` | `177.20` | `88.61` (`2.58x`) |
| **Total WebP bytes (`768`+`960`+`1536`)** | **`117,002 B`** | **`117,412 B` (+0.35%)** | **`124,080 B` (+6.05%)** |

### Strict Parity Mode (`effort = 4`, `quality = 80`) — Measured 2026-12-02T18:56:15Z

Command: `php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=4 --profile --json-out=benchmarks/results-latest.json`

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | Total 30x (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| Pure PHP GD (`GdImageVariantGenerator`) | `595.415` | `579.842` | `936.515` | `17,862.49` | `277.990` |
| PHP → `ext-php-rs` (`effort = 4`) | `213.539` | `177.287` | `518.560` | `6,406.32` | `224.938` |
| Direct Rust core (`effort = 4`) | `209.676` | `188.453` | `367.301` | `6,308.70` | `225.931` |

- **Before vs after optimization (PHP → `ext-php-rs`, `effort = 4`):**
  - Median wall: `187.355 ms` → `177.287 ms`
  - CPU / iter: `235.748 ms` → `224.938 ms`
  - Integration overhead vs direct Rust: `+26.387 ms (+14.09%)` → **`+3.863 ms (+1.84%)` mean wall** and `-0.993 ms` CPU (within measurement noise)

### Fast Horizon Preset (`effort = 2`, `quality = 80`) — Measured 2026-12-02T18:56:38Z

Command: `php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=2 --profile --json-out=benchmarks/results-effort2.json`

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | Total 30x (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| Pure PHP GD (`GdImageVariantGenerator`) | `394.063` | `375.561` | `543.854` | `11,821.92` | `295.481` |
| PHP → `ext-php-rs` (`effort = 2`) | `117.793` | `111.934` | `160.510` | `3,533.86` | `133.008` |
| Direct Rust core (`effort = 2`) | `103.741` | `97.266` | `155.061` | `3,115.82` | `128.201` |

- **Application-level gain (PHP GD → PHP + `ext-php-rs`, `effort = 2`):** `3.35x` mean wall speedup (`276.269 ms` saved per call), `3.39x` p95 wall speedup, `2.22x` CPU speedup, with `+6.05%` total WebP output size (`124,080 B` vs `117,002 B`).
- **Integration overhead (PHP + `ext-php-rs` vs Direct Rust core):** `+14.052 ms` mean wall (`+13.55%`), `+5.449 ms` p95 wall, `+4.806 ms` CPU per iteration.

---

## 2. Massive Async Fan-Out: 100,000 Concurrent 1-Second Jobs (`ConcurrentTaskRunner`)

- **Measured on:** 2026-12-02T18:59:05Z
- **Command:** `NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php --json-out=benchmarks/results-concurrency.json`
- **Workload:** Every job waits `1,000 ms` (simulating a slow database query or upstream API call) and returns a checksum value.

| Runner | Jobs | Wall (ms) | CPU (ms) | Peak Mem (MB) | Bytes / Job |
| --- | ---: | ---: | ---: | ---: | ---: |
| PHP sequential (measured 3-job sample) | `3` | `3,008.1` | `~0.5` | n/a | n/a |
| PHP sequential (exact 100k calculation) | `100,000` | `100,000,000` (`27h 46m 40s`) | n/a | n/a | n/a |
| PHP 8.4 Fibers (event loop) | `1,000` | `1,021.4` | `25.3` | `18.00` | `16,777` |
| PHP 8.4 Fibers (event loop) | `10,000` | `1,208.2` | `258.2` | `168.00` | `17,406` |
| PHP → Rust Tokio sidecar (`ConcurrentTaskRunner`) | `1,000` | `1,029.8` | `3.6` | `8.80` | `557` |
| PHP → Rust Tokio sidecar (`ConcurrentTaskRunner`) | `10,000` | `1,066.5` | `20.1` | `12.88` | `408` |
| **PHP → Rust Tokio sidecar (`ConcurrentTaskRunner`)** | **`100,000`** | **`1,105.4`** | **`455.4`** | **`44.36`** | **`329`** |

- **100,000 concurrent 1-second jobs from Laravel PHP:** Completed in **`1.105 seconds`** (`90,465x` faster than sequential `27h 46m 40s`) using **`44.36 MB` live peak RSS** (`329 bytes` per concurrent task).
- **PHP 8.4 Fibers comparison at 10,000 jobs:** PHP Fibers used **`168.00 MB`** (`17,406 bytes/job`, **`52.9x` larger** than Rust Tokio's `329 bytes/job`) and **`258.2 ms` CPU** (`12.8x` more CPU than Rust Tokio's `20.1 ms`). Scaling PHP Fibers to `100,000` jobs requires ~`1.74 GB` RAM and exceeds default PHP memory limits.

---

## 3. Real Concurrent HTTP Requests (`ConcurrentHttpClient`, `laravel-rust =0.1.4`)

- **Measured on:** 2026-12-02T18:59:05Z against a local Tokio HTTP/1.1 keep-alive server (`laravel-rust-bridge-bench --http-server`)
- **Command:** `NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php --json-out=benchmarks/results-concurrency.json`

| Scenario & Client | Requests | Wall (ms) | PHP CPU (ms) | Wall Speedup |
| --- | ---: | ---: | ---: | ---: |
| `50 × 100ms` \| PHP sequential (`curl_exec`) | `50` | `5,168.7` | `8.92` | `1.00x` |
| `50 × 100ms` \| PHP `curl_multi` (`Http::pool` engine) | `50` | `105.9` | `3.78` | `48.8x` |
| `50 × 100ms` \| PHP → `laravel-rust =0.1.4` sidecar | `50` | `125.5` | `1.23` | `41.2x` (`3.1x` less PHP CPU) |
| `200 × 100ms` \| PHP `curl_multi` (`Http::pool` engine) | `200` | `158.8` | `15.64` | `1.00x` |
| **`200 × 100ms` \| PHP → `laravel-rust =0.1.4` sidecar** | **`200`** | **`114.6`** | **`1.11`** | **`1.39x` (`14.1x` less PHP CPU)** |
| `5 × 100 × 50ms` \| PHP fresh `curl_multi` per request | `500` | `299.9` | `40.26` | `1.00x` |
| **`5 × 100 × 50ms` \| PHP → `laravel-rust` pooled sidecar** | **`500`** | **`285.2`** | **`3.53`** | **`1.05x` (`11.4x` less PHP CPU)** |

- At small batch sizes (`50` plain loopback calls), `curl_multi` is slightly faster in wall time (`105.9 ms` vs `125.5 ms`) because JSON-RPC framing adds fixed IPC overhead.
- At higher concurrency (`200` simultaneous requests), `laravel-rust =0.1.4` beats `curl_multi` on both wall time (`114.6 ms` vs `158.8 ms`, `1.39x`) and PHP worker CPU (`1.11 ms` vs `15.64 ms`, `14.1x` less PHP CPU).
- Across repeated batches (`500` requests), offloading HTTP I/O to the pooled Tokio sidecar cuts PHP worker CPU by `11.4x` (`3.53 ms` vs `40.26 ms`).

---

## Measurements Not Collected

- **Linux x86_64 / arm64 PHP 8.4 production numbers:** All measurements above ran on macOS `arm64`. The same benchmark commands run unchanged on Linux.
- **Live Redis + Laravel Horizon multi-worker throughput:** Horizon job classes and `tags()` were verified with `dispatch_sync`; live multi-worker Redis/Horizon saturation was not measured.
- **100,000 PHP Fibers run:** Stopped PHP Fibers at `10,000` jobs (`168 MB`) to avoid OOM (~`1.74 GB` projected) inside a standard `512M` PHP process.
