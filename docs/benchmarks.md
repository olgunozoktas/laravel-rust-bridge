# Benchmarks: Image Variants, 100,000 Concurrent Tasks, and Concurrent HTTP

All measurements below ran uncontended on macOS (`Darwin arm64`), PHP `8.4.24` (NTS, GD `2.3.3` with `libwebp`), and Rust `1.99.1` (`--release`, `opt-level = 3`, `lto = "thin"`, `codegen-units = 1`).

---

## 1. Three-Tier WebP Variant Benchmark (`ImageVariantGenerator`)

- **Fixture:** Deterministic `1920x1080` RGB PNG screenshot (`benchmarks/fixtures/screenshot-1920x1080.png`, `216,452` bytes)
- **Target widths:** `[768, 960, 1536]` → `768x432`, `960x540`, `1536x864` (verified identical across all three tiers)
- **Sample size:** `30` measured iterations after `5` warmup iterations

### Optimizations Applied in `bridge-image-variants` & `laravel-rust-bridge-ext`

1. **Single-pass decode with zero-copy pixel ownership:** Uses one `ImageReader::into_decoder()` to validate dimensions before decoding, then calls `DynamicImage::into_rgb8()` / `into_rgba8()` to move the decoded `Vec<u8>` directly without copying 6.2 MiB of pixels.
2. **Direct YUV420 `libwebp-sys` import (`use_argb = 0`) + zero-copy `vec_webp_writer`:** Eliminates ARGB intermediate copies, C `WebPMemoryWriter` reallocations, and a second `memcpy` into Rust memory.
3. **Adaptive `libwebp` multi-threading (`thread_level = 1` for ≥ 600k pixels):** Parallelizes macroblock encoding inside the critical-path `1536x864` variant while keeping smaller variants (`768x432`, `960x540`) free of pthread wake overhead.
4. **Persistent bounded 2-worker pool (`pool.rs`) + reusable `thread_local!` `Resizer` and scratch buffer (`THREAD_SCRATCH`):** Eliminates per-call thread creation and multi-MiB resize buffer `mmap`/page faults while running `[768, 960, 1536]` concurrently.
5. **Cached `NativeExtensionDetector::inspect()` & configurable `effort` (`0..=6`, default `4`):** Avoids redundant PHP FFI probes and exposes fast WebP presets such as `effort = 2` (which PHP's `imagewebp()` cannot configure).

### Direct Rust Stage Breakdown (Single `1920×1080` Screenshot, Quality 80)

| Stage | Rust `effort = 4` (ms) | Rust `effort = 2` (ms) |
| --- | ---: | ---: |
| PNG decode (once, zero-copy) | `4.42` | `4.38` |
| Resize `768` + `960` + `1536` (sum) | `13.21` (`3.09` + `2.78` + `7.34`) | `13.32` (`3.13` + `2.72` + `7.47`) |
| WebP encode `768` + `960` + `1536` (sum) | `77.26` (`12.65` + `18.58` + `46.03`) | `39.50` (`6.51` + `9.74` + `23.25`) |
| Sequential sum (all 3 variants) | `94.89` | `57.21` |
| **Parallel wall time (`PHP → ext-php-rs`)** | **`57.79`** | **`35.51`** |
| **Total WebP bytes (`768` + `960` + `1536`)** | **`117,412 B`** (vs GD `117,002 B`, `+0.35%`) | **`124,080 B`** (vs GD `117,002 B`, `+6.05%`) |

### Strict Parity Mode (`effort = 4`, `quality = 80`) — Measured 2026-12-02T19:45:43Z

Command: `php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=4 --profile --json-out=benchmarks/results-latest.json`

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | Total 30x (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| Pure PHP GD (`GdImageVariantGenerator`) | `131.205` | `130.574` | `137.186` | `3,936.18` | `130.767` |
| **PHP → `ext-php-rs` (`effort = 4`)** | **`57.793`** | **`57.779`** | **`58.419`** | **`1,733.81`** | **`94.724`** |
| Direct Rust core (`effort = 4`) | `58.018` | `57.841` | `59.172` | `1,742.57` | `95.354` |

- **Application-level gain (PHP GD → PHP + `ext-php-rs`, identical `effort = 4`):** **`2.27x` mean wall speedup** (`73.412 ms` saved per call), **`2.35x` p95 wall speedup**, and **`1.38x` CPU speedup**.
- **Integration overhead (PHP + `ext-php-rs` vs Direct Rust core):** **`-0.226 ms` (`-0.39%`)** mean wall delta, `-0.753 ms` p95 delta, and `-0.630 ms` CPU/iter delta — within run-to-run measurement noise (effectively zero FFI overhead).

### Fast Horizon Preset (`effort = 2`, `quality = 80`) — Measured 2026-12-02T19:46:02Z

Command: `php benchmarks/run_all.php --iterations=30 --warmup=5 --effort=2 --profile --json-out=benchmarks/results-effort2.json`

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | Total 30x (ms) | CPU / iter (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| Pure PHP GD (`GdImageVariantGenerator`) | `146.227` | `133.219` | `290.091` | `4,386.84` | `136.822` |
| **PHP → `ext-php-rs` (`effort = 2`)** | **`35.512`** | **`35.517`** | **`35.928`** | **`1,065.40`** | **`57.677`** |
| Direct Rust core (`effort = 2`) | `35.458` | `35.386` | `36.297` | `1,064.82` | `57.731` |

- **Application-level gain (PHP GD → PHP + `ext-php-rs`, `effort = 2`):** **`4.12x` mean wall speedup** (`110.715 ms` saved per call; `3.70x` even against GD's clean `131.205 ms` run), **`8.07x` p95 wall speedup** (`3.82x` against GD's `137.186 ms` p95), and **`2.37x` CPU speedup**, with `+6.05%` total WebP output size (`124,080 B` vs `117,002 B`).
- **Integration overhead (PHP + `ext-php-rs` vs Direct Rust core):** **`+0.055 ms` (`+0.15%`, 55 microseconds)** mean wall delta, `-0.369 ms` p95 delta, and `-0.054 ms` CPU/iter delta.

---

## 2. Massive Async Fan-Out: 100,000 Concurrent 1-Second Jobs (`ConcurrentTaskRunner`)

- **Measured on:** 2026-12-02T19:46:59Z
- **Command:** `NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php --json-out=benchmarks/results-concurrency.json`
- **Workload:** Every job waits `1,000 ms` (simulating a slow database query or upstream API call) and returns a checksum value.

| Runner | Jobs | Wall (ms) | CPU (ms) | Peak Mem (MB) | Bytes / Job |
| --- | ---: | ---: | ---: | ---: | ---: |
| PHP sequential (measured 3-job sample) | `3` | `3,007.4` | `~0.5` | n/a | n/a |
| PHP sequential (exact 100k calculation) | `100,000` | `100,000,000` (`27h 46m 40s`) | n/a | n/a | n/a |
| PHP 8.4 Fibers (event loop) | `1,000` | `1,011.1` | `24.3` | `18.00` | `16,777` |
| PHP 8.4 Fibers (event loop) | `10,000` | `1,055.5` | `157.2` | `168.00` | `17,406` |
| PHP → Rust Tokio sidecar (`ConcurrentTaskRunner`) | `1,000` | `1,004.0` | `3.3` | `9.23` | `557` |
| PHP → Rust Tokio sidecar (`ConcurrentTaskRunner`) | `10,000` | `1,007.2` | `50.5` | `13.83` | `457` |
| **PHP → Rust Tokio sidecar (`ConcurrentTaskRunner`)** | **`100,000`** | **`1,079.3`** | **`748.2`** | **`48.34`** | **`368`** |

- **100,000 concurrent 1-second jobs from Laravel PHP:** Completed in **`1.079 seconds`** (`92,653x` faster than sequential `27h 46m 40s`) using **`48.34 MB` live peak RSS** (`368 bytes` per concurrent task).
- **PHP 8.4 Fibers comparison at 10,000 jobs:** PHP Fibers used **`168.00 MB`** (`17,406 bytes/job`, **`47.3x` larger** than Rust Tokio's `368 bytes/job`) and **`157.2 ms` CPU** (`3.1x` more CPU than Rust Tokio's `50.5 ms`). Scaling PHP Fibers to `100,000` jobs requires ~`1.74 GB` RAM and exceeds default PHP memory limits.

---

## 3. Real Concurrent HTTP Requests (`ConcurrentHttpClient`, `laravel-rust =0.1.4`)

- **Measured on:** 2026-12-02T19:46:59Z against a local Tokio HTTP/1.1 keep-alive server (`laravel-rust-bridge-bench --http-server`)
- **Command:** `NO_PROXY=127.0.0.1,localhost php benchmarks/run_concurrency_bench.php --json-out=benchmarks/results-concurrency.json`

| Scenario & Client | Requests | Wall (ms) | PHP CPU (ms) | Wall Speedup |
| --- | ---: | ---: | ---: | ---: |
| `50 × 100ms` \| PHP sequential (`curl_exec`) | `50` | `5,103.9` | `6.61` | `1.00x` |
| `50 × 100ms` \| PHP `curl_multi` (`Http::pool` engine) | `50` | `105.0` | `4.23` | `48.6x` |
| `50 × 100ms` \| PHP → `laravel-rust =0.1.4` sidecar | `50` | `111.7` | `0.94` | `45.7x` (`4.5x` less PHP CPU) |
| `200 × 100ms` \| PHP `curl_multi` (`Http::pool` engine) | `200` | `138.9` | `10.50` | `1.00x` |
| **`200 × 100ms` \| PHP → `laravel-rust =0.1.4` sidecar** | **`200`** | **`112.8`** | **`1.19`** | **`1.23x` (`8.8x` less PHP CPU)** |
| `5 × 100 × 50ms` \| PHP fresh `curl_multi` per request | `500` | `291.3` | `33.69` | `1.00x` |
| **`5 × 100 × 50ms` \| PHP → `laravel-rust` pooled sidecar** | **`500`** | **`277.1`** | **`3.83`** | **`1.05x` (`8.8x` less PHP CPU)** |

- At small batch sizes (`50` plain loopback calls), `curl_multi` is slightly faster in wall time (`105.0 ms` vs `111.7 ms`) because NDJSON IPC adds fixed framing overhead, while Rust still cuts PHP CPU by `4.5x`.
- At higher concurrency (`200` simultaneous requests), `laravel-rust =0.1.4` beats `curl_multi` on both wall time (`112.8 ms` vs `138.9 ms`, `1.23x`) and PHP worker CPU (`1.19 ms` vs `10.50 ms`, `8.8x` less PHP CPU).
- Across repeated batches (`500` requests), offloading HTTP I/O to the pooled Tokio sidecar cuts PHP worker CPU by `8.8x` (`3.83 ms` vs `33.69 ms`).

---

## 4. Sidecar Round Trip: TCP Loopback vs Unix Domain Socket

- **Workload:** `100,000` `system.health` calls through `SidecarTransport` on one persistent connection, after `2,000` warmup calls, against the async-fanout reference sidecar.
- **Command:** `php benchmarks/run_sidecar_rtt_bench.php --iterations=100000` (add `--json-out=<path>` for JSON). Measured 2026-12-05T23:16Z (third of three runs; the other two gave TCP `21.9`/`23.6 µs` and Unix `12.4`/`15.8 µs` mean) on macOS `arm64` (14 cores), PHP `8.4.24`, Rust `1.99.1` `--release`.

| Transport | Mean (µs) | Median (µs) | p95 (µs) | Sidecar CPU per call (µs) |
| --- | ---: | ---: | ---: | ---: |
| `tcp://127.0.0.1` | `22.957` | `20.500` | `36.042` | `10.100` |
| **`unix://` socket** | **`11.868`** | **`10.083`** | **`19.875`** | **`7.000`** |

- **Use `unix://` when PHP and the sidecar run on the same host:** the mean round trip falls by `48%` and the sidecar CPU per call by `31%`. The socket is created with mode `0600`, so only the owner of the sidecar process can connect to it.
- **Two Tokio worker threads by default:** each sidecar starts 2 worker threads (`--worker-threads`, or `TOKIO_WORKER_THREADS` when the flag is not given). On a 14-core machine (2026-12-06) one worker per core gave 15 idle threads; 2 workers give 3. Idle RSS fell from `2.66 MB` to `2.08 MB` (async-fanout) and from `8.42 MB` to `7.79 MB` (http). With 100,000 fan-out jobs the sidecar used `127`–`175 ms` CPU with 2 workers and `706`–`736 ms` with 14 workers, at the same wall time (`1074`–`1101 ms` and `1079`–`1084 ms`; two alternating runs of `benchmarks/run_concurrency_bench.php`). The HTTP batches had the same wall time with both counts. Raise `--worker-threads` only when one sidecar does CPU-heavy work for many parallel PHP workers.

---

## 5. Sidecar Pipelining: `call()` vs `callMany()`

- **Workload:** `system.health` calls on one persistent connection against the async-fanout reference sidecar. Each round sends the batch as single `call()`s, then as one `callMany()` batch. The table gives the median time per call over the rounds.
- **Command:** `php benchmarks/run_sidecar_pipeline_bench.php --batch=1000 --rounds=20` (add `--json-out=<path>` for JSON). Measured 2026-12-06 at 03:13 and 03:14 +02:00 on macOS `arm64` (14 cores), PHP `8.4.24`, Rust `1.99.1` `--release`. The host was under memory pressure (16 GB of swap in use), so the single-call times are higher than in §4. The ranges are two runs (20 and 30 rounds).

| Batch | Transport | `call()` (µs per call) | `callMany()` (µs per call) | Speedup |
| ---: | --- | ---: | ---: | ---: |
| `10` | `tcp://127.0.0.1` | `65.7` | `18.8` | `3.50x` |
| `10` | `unix://` socket | `28.0` | `11.7` | `2.39x` |
| `100` | `tcp://127.0.0.1` | `49.1` | `10.5` | `4.66x` |
| `100` | `unix://` socket | `23.3` | `6.6` | `3.53x` |
| `1000` | `tcp://127.0.0.1` | `40.6`–`66.7` | `10.6`–`11.9` | `3.84x`–`5.58x` |
| `1000` | `unix://` socket | `19.0`–`35.6` | `5.8`–`8.2` | `3.31x`–`4.37x` |

- **Use `callMany()` when one request makes many independent sidecar calls:** the batch pays about one round trip, so the time per call falls to the sidecar's own work per frame. The sidecar still runs the frames of one connection one after another.

---

## 6. Wave 46 (`v0.14.0`) Hot-Path Microbenchmarks (Linux `x86_64`)

Measured on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`, 2026-12-29):

| Microbenchmark | Before (`v0.13.0`) | After (`v0.14.0`) | Speedup / Delta |
| --- | ---: | ---: | --- |
| **`zeroize_slice` (`4 MiB` max frame buffer, 200 iters, 20 warmup)** | `2,105.03 µs` mean (`2,925.35 µs` p95, `1.99 GB/s`) | **`265.50 µs` mean (`323.24 µs` p95, `15.80 GB/s`)** | **`7.93x` mean** (`9.05x` p95) |
| **`zeroize_slice` (`64 KiB` conn buffer, 2,000 iters, 100 warmup)** | `28.15 µs` mean (`35.50 µs` p95, `2.33 GB/s`) | **`4.07 µs` mean (`3.51 µs` p95, `16.11 GB/s`)** | **`6.92x` mean** (`10.11x` p95) |
| **Opaque `RGBA8 → RGB8` (`1920x1080` PNG color_type=6 → `[768, 960, 1536]`, `effort = 4`, 15 iters)** | `260.41 ms` (`v0.13.0`) · `183.49 ms` (uncompacted A/B, `117,646 B`) | **`171.13 ms` (`117,412 B`, `-25%` pixel RAM)** | **`1.52x` vs `v0.13.0`** · **`1.07x` A/B** |
| **Opaque `RGBA8 → RGB8` (`effort = 2`, 15 iters)** | `101.38 ms` (`v0.13.0`) · `99.57 ms` (uncompacted A/B, `124,312 B`) | **`98.06 ms` (`124,080 B`, `-25%` pixel RAM)** | **`1.03x` vs `v0.13.0`** · **`1.02x` A/B** |
| **`SidecarTransport` error-handler hook (`100k` RPC cycles)** | `22.33 ms` (`0.223 µs/call`, per-RPC closure + ref-cell) | **`9.96 ms` (`0.100 µs/call`, cached static closure)** | **`2.24x` faster** (`0` per-RPC allocs) |
| **Persistent TCP `system.health` RTT (`20k` calls, 2k warmup)** | `144.36 µs` mean (`54.75 µs` median) | **`131.14 µs` mean** (`70.37 µs` Unix mean, `52.58 µs` median) | **`-9.2%` TCP mean RTT** |

---

## 7. Wave 47 (`v0.15.0`) Wire Lexer, SSRF Policy, Image Cap & Bounded Framing Benchmarks (Linux `x86_64`)

Measured uncontended on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`, 2026-12-30):

| Benchmark | Before (`v0.14.0`) | After (`v0.15.0`) | Measured Gain |
| --- | ---: | ---: | --- |
| **Sidecar RPC wire lexing (`4 KiB` raw frame, 10k iters, 500 warmup)** | `38.77 µs` mean (`45.06 µs` p95, `98.1 MiB/s`) | **`27.92 µs` mean (`28.11 µs` p95, `136.2 MiB/s`)** | **`1.39x` mean** (`1.60x` p95) |
| **Sidecar RPC wire lexing (`64 KiB` raw frame, 2k iters, 100 warmup)** | `597.17 µs` mean (`674.66 µs` p95, `101.9 MiB/s`) | **`469.63 µs` mean (`596.19 µs` p95, `129.6 MiB/s`)** | **`1.27x` mean** (`+27.2%` MiB/s) |
| **Sidecar RPC wire lexing (`64 KiB` Value frame, 2k iters)** | `1,148.17 µs` mean | **`914.31 µs` mean** | **`1.26x` faster** |
| **Sidecar RPC wire lexing (`256 KiB` raw frame, 500 iters, 50 warmup)** | `2,610.47 µs` mean (`2,696.85 µs` p95, `95.2 MiB/s`) | **`1,989.75 µs` mean (`2,088.01 µs` p95, `124.9 MiB/s`)** | **`1.31x` mean** (`1.29x` p95) |
| **SSRF IP validation (`is_blocked_ip` w/ `::/96`, 1M ops)** | — | **`16.21 ns/op`** (**`61.67 M ops/s`**) | Unconditional `::/96` + embedded IPv4 |
| **Host allowlist validation (`is_valid_host_pattern` w/ `..`, 500k ops)** | — | **`142.02 ns/op`** (**`7.04 M ops/s`**) | Double-dot & FQDN strict validation |
| **`max_input_bytes` pre-decode reject (`40 MiB > 32 MiB`, 100k ops)** | — | **`131.26 ns/op`** (`0.13 µs/op`) | Zero pixel decode allocation |
| **Persistent TCP `system.health` RTT (`20k` calls, bounded `fgets`)** | `131.14 µs` mean (`v0.14.0`) | **`128.48 µs` mean** (`110.12 µs` median, `203.05 µs` p95) | **`-2.0%` RTT** (`128.51 µs` Unix) |
| **WebP `1920x1080` RGB (`effort = 4`, 15 iters, 3 warmup)** | `698.32 ms` GD (`1,541.01 ms` p95) | **`189.03 ms` PHP→Rust** (`154.61 ms` Direct Rust) | **`3.69x` mean** (`6.81x` p95) |
| **WebP `1920x1080` RGB (`effort = 2`, 15 iters, 3 warmup)** | `541.71 ms` GD (`641.96 ms` p95) | **`90.56 ms` PHP→Rust** (`70.14 ms` Direct Rust) | **`5.98x` mean** (`6.18x` p95) |

---

## 8. Wave 48 (`v0.16.0`) Bounded Write Buffer, Zero-Relex `RawValue`, Cached Health & Zero-Alloc Content-Type Benchmarks (Linux `x86_64`)

Measured uncontended on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`, 2026-12-30):

| Benchmark | Before (`v0.15.0`) | After (`v0.16.0`) | Measured Gain |
| --- | ---: | ---: | --- |
| **Bounded `write_buf` (`16 MiB` near-limit `Raw` frame, 30 iters, 5 warmup)** | `30,455.11 µs` (`33.27 ms` p95, `32.00 MiB` cap) | **`17,807.57 µs` (`20.28 ms` p95, `16.00 MiB` exact)** | **`1.71x` faster** · **`2.00x` less peak heap** |
| **Bounded `write_buf` (`1 MiB` near-limit `Raw` frame, 200 iters, 20 warmup)** | `978.97 µs` (`1,264.36 µs` p95, `2.00 MiB` cap) | **`943.35 µs` (`1,210.21 µs` p95, `1.00 MiB` exact)** | **`1.04x` faster** · **`2.00x` less peak heap** |
| **HTTP `RawValue` serialization (`64 KiB` batch, 1k iters, 100 warmup)** | `111.15 µs` (`142.11 µs` p95) | **`70.71 µs` (`110.27 µs` p95)** | **`1.57x` mean** (`1.29x` p95) |
| **HTTP `RawValue` serialization (`512 KiB` batch, 300 iters, 30 warmup)** | `750.93 µs` (`940.74 µs` p95) | **`463.00 µs` (`548.84 µs` p95)** | **`1.62x` mean** (`1.71x` p95) |
| **HTTP `RawValue` serialization (`4 MiB` batch, 50 iters, 10 warmup)** | `5,836.22 µs` (`6,538.56 µs` p95) | **`3,741.82 µs` (`4,018.46 µs` p95)** | **`1.56x` mean** (`1.63x` p95) |
| **Cached `system.health` serialize (`50k` iters, 5k warmup, Rust)** | `3.230 µs` (`3.079 µs` p95, `json!()` DOM) | **`0.240 µs` (`0.224 µs` p95, `OnceLock` Raw)** | **`13.45x` mean** (`13.75x` p95) |
| **Zero-alloc `has_conflicting_content_type` (`5M` iters)** | `196.50 ns/op` (`Option<String>`) | **`108.83 ns/op`** (**`9.19 M ops/s`**, `0 B` allocs) | **`1.81x` faster** · zero allocs |
| **Persistent TCP `system.health` RTT (`20k` calls, 2k warmup)** | `128.48 µs` mean (`v0.15.0`) | **`120.95 µs` mean** (`99.44 µs` median, `198.17 µs` p95) | **`-5.9%` RTT** (`124.34 µs` Unix) |

---

## 9. Wave 49 (`v0.17.0`) Bounded HTTP Batch Serialization, Redaction Parity & Live Sidecar RTT Benchmarks (Linux `x86_64`)

Measured uncontended on Linux `x86_64` (PHP `8.3.6`, Rust `1.100.0 --release`, 2026-12-30):

| Benchmark | Before (`v0.16.0`) | After (`v0.17.0`) | Measured Gain |
| --- | ---: | ---: | --- |
| **HTTP Oversized Batch (`20 MiB > 16 MiB` wire cap, fail-fast)** | `40,100.89 µs` (`72.88 ms` p95, `20.00 MiB` cap) | **`0.29 µs` (`0.27 µs` p95, `0 B` allocated)** | **`138,279x` faster** · **`-20.00 MiB` wasted heap** |
| **HTTP Escape-Heavy Batch (`2.04 MiB` raw → `2.75 MiB` JSON, 50 iters)** | `17,412.61 µs` (`24.47 ms` p95, `4.01 MiB` cap) | **`16,374.55 µs` (`22.94 ms` p95, `2.75 MiB` cap)** | **`1.06x` faster** · **`-31.4%` peak heap** (0 reallocs) |
| **HTTP Bounded Batch (`512 KiB` normal, `BoundedJsonWriter`, 200 iters)** | — | **`655.66 µs` mean (`307.12 µs` p50, `514.04 KiB` cap)** | Bounded exact pre-size · zero 2x doubling |
| **Persistent Unix `system.health` RTT (`20k` calls, 2k warmup)** | — | **`126.71 µs` mean** (`106.61 µs` p50, `213.90 µs` p95) | `50.0 µs` sidecar CPU/call |
| **Persistent TCP `system.health` RTT (`20k` calls, 2k warmup)** | — | **`131.91 µs` mean** (`104.24 µs` p50, `239.34 µs` p95) | `50.0 µs` sidecar CPU/call |
| **PHP `HttpBatchRequest::redactUrlCredentials()` (clean query email, 50k)** | — | **`6.026 µs/op`** (**`165,952 ops/s`**) | Query `@` preserved |
| **PHP `HttpBatchRequest::redactUrlCredentials()` (schemeless `://`, 50k)** | Bypassed (`v0.16.0`) | **`6.065 µs/op`** (**`164,892 ops/s`**) | RFC 3986 scheme boundary |
| **PHP `HttpBatchRequest::redactUrlCredentials()` (host-only + prose email, 50k)** | Corrupted prose (`v0.16.0`) | **`7.939 µs/op`** (**`125,960 ops/s`**) | Prose email preserved |
| **PHP `HttpBatchRequest::redactUrlCredentials()` (tab-after-CRLF, 50k)** | Bypassed (`v0.16.0`) | **`9.450 µs/op`** (**`105,816 ops/s`**) | WHATWG `\r`/`\n`/`\t` parity |

---

## Measurements Not Collected

- **Live Redis + Laravel Horizon multi-worker throughput:** Horizon job classes and `tags()` were verified with `dispatch_sync`; live multi-worker Redis/Horizon saturation was not measured.
- **100,000 PHP Fibers run:** Stopped PHP Fibers at `10,000` jobs (`168 MB`) to avoid OOM (~`1.74 GB` projected) inside a standard `512M` PHP process.
