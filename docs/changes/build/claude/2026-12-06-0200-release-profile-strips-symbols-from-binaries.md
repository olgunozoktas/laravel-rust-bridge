# Release profile strips symbols from binaries

Date: 2026-12-06 02:00 +0200. Agent: claude.

- **What changed:** `[profile.release]` in the workspace `Cargo.toml` has `strip = "symbols"`. Release files on
  macOS arm64 (Rust 1.99.1, 2026-12-06): `laravel-rust-async-fanout-sidecar` 1,173,888 to 908,128 bytes (-22.6 %),
  `laravel-rust-http-sidecar` 17,386,720 to 13,927,808 bytes (-19.9 %), `liblaravel_rust_image_variants.dylib`
  3,995,200 to 3,515,344 bytes (-12.0 %), `laravel-rust-bridge-bench` 4,319,232 to 3,775,584 bytes (-12.6 %). The
  extension still exports `get_module`, and PHP loads it. An A/B round-trip run (6 rounds each, 20,000 health calls)
  showed no speed or memory difference.
- **The command:** `cargo build --release -p laravel-rust-image-variants-ext -p laravel-rust-http-sidecar -p laravel-rust-async-fanout-sidecar`
- **When to run it:** for each release build. A debug build keeps its symbols.
- **What it must never do:** remove the exported symbols that PHP needs (`get_module`); check with
  `nm -gU target/release/liblaravel_rust_image_variants.dylib | grep get_module`. Never pair it with
  `panic = "abort"`: the extension needs unwinding for `catch_unwind`. A panic backtrace of a release binary shows no
  function names; build without `strip` to read one.
