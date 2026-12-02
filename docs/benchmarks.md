# Three-Tier WebP Variant Benchmark

- **Measured on:** 2026-12-02T18:06:17Z
- **Environment:** macOS (Darwin `arm64`), PHP `8.4.24` (NTS, GD `2.3.3` with `libwebp`), Rust `1.99.1` (`--release`, `opt-level = 3`, `lto = "thin"`, `codegen-units = 1`)
- **Fixture:** Deterministic `1920x1080` RGB PNG screenshot (`benchmarks/fixtures/screenshot-1920x1080.png`, `216,452` bytes)
- **Target widths:** `[768, 960, 1536]` → output dimensions `768x432`, `960x540`, `1536x864` (verified identical across all three tiers)
- **Encoder settings:** Lossy WebP at quality `80` via `libwebp` default effort (`method = 4`) on both PHP GD (`imagewebp(..., 80)`) and Rust (`webp::Encoder::from_rgb(...).encode(80.0)`), single PNG decode per iteration
- **Sample size:** `30` measured iterations after `5` unmeasured warmup iterations

## Reproducing the Benchmark

```bash
php benchmarks/run_all.php --iterations=30 --warmup=5 --json-out=benchmarks/results-latest.json
```

## Output Parity (Quality 80, Lossy WebP)

| Variant | PHP GD (`imagewebp`) | Rust (`webp` / `libwebp`) |
| --- | ---: | ---: |
| `768x432` | `21,974 B` | `21,666 B` |
| `960x540` | `35,024 B` | `30,162 B` |
| `1536x864` | `60,004 B` | `65,584 B` |
| **Total** | **`117,002 B`** | **`117,412 B` (+0.35%)** |

## Measured Latency and CPU Time

| Tier | Mean wall (ms) | Median wall (ms) | p95 wall (ms) | Total wall, 30x (ms) | CPU / iter (ms) | User CPU, 30x (ms) | Sys CPU, 30x (ms) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Pure PHP GD (`GdImageVariantGenerator`) | `392.014` | `370.298` | `482.061` | `11,760.48` | `303.434` | `8,654.17` | `448.84` |
| PHP → `ext-php-rs` (`NativeImageVariantGenerator`) | `213.695` | `187.355` | `367.900` | `6,410.92` | `235.748` | `6,608.02` | `464.42` |
| Direct Rust core (`bridge-image-variants`) | `187.309` | `175.557` | `284.604` | `5,627.34` | `233.183` | `6,544.23` | `451.25` |

## Application-Level Gain (PHP GD → PHP + `ext-php-rs`)

- **Mean wall-clock speedup:** `1.83x` (`178.319 ms` saved per screenshot call)
- **Median wall-clock speedup:** `1.98x` (`182.944 ms` saved per call)
- **p95 wall-clock speedup:** `1.31x` (`482.061 ms` → `367.900 ms`)
- **Total CPU time speedup:** `1.29x` (`303.434 ms` → `235.748 ms` CPU per iteration)

Because `bridge-image-variants` decodes the screenshot once into RGB8 and resizes/encodes the three variants concurrently with `fast_image_resize` SIMD and bounded `std::thread::scope` threads, wall-clock latency drops below total CPU time (`187 ms` median wall vs `236 ms` CPU across threads).

## Integration Overhead (PHP + `ext-php-rs` vs Direct Rust Core)

- **CPU overhead per call:** `+2.565 ms` (`+1.10%` over direct Rust CPU time)
- **Median wall-clock delta:** `+11.798 ms` (`+6.72%`)
- **Mean wall-clock delta:** `+26.387 ms` (`+14.09%`)
- **p95 wall-clock delta:** `+83.296 ms` (includes workstation OS scheduler jitter across spawned scoped threads)

The actual FFI marshaling and PHP DTO construction cost is ~`2.6 ms` of CPU time for transferring the 216 KB PNG slice in (zero-copy `BinarySlice`) and returning three WebP binary strings (~117 KB total) inside a PHP `ZendHashTable`.

## Measurements Not Collected

- **Linux x86_64 / arm64 PHP 8.4 production numbers:** This benchmark ran on macOS arm64. Linux build steps are documented in [building-the-extension.md](building-the-extension.md), and the same `php benchmarks/run_all.php` harness runs unchanged on Linux.
- **Multi-worker Redis + Laravel Horizon saturation benchmark:** Horizon job integration (`GenerateScreenshotVariantsJob` and `ProcessProductScreenshotJob`) was verified with `dispatch_sync`, while multi-process Horizon throughput under Redis was not measured in this environment.
