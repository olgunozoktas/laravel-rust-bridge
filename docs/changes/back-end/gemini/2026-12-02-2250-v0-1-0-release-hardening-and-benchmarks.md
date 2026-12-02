# Change Note: v0.1.0 Release Hardening, Performance Pass, and Verification

- **Date:** 2026-12-02 22:50
- **Lane:** back-end
- **Scope:** Performance optimizations, DNS-rebinding and FFI security hardening, release verification, benchmarks, and changelog.

## Summary of Changes

1. **Image Pipeline & FFI Optimizations (`rust/core/image-variants/src/lib.rs`, `rust/ext/src/lib.rs`, `src/Native/NativeImageVariantGenerator.php`):**
   - Replaced duplicate format probing and `to_rgb8()` pixel cloning with single-pass `ImageReader::into_decoder()` and zero-copy `DynamicImage::into_rgb8()` / `into_rgba8()`.
   - Added bounded `thread_local!` `THREAD_SCRATCH` destination buffer reuse to cut per-call multi-MiB resize allocations and page faults (`cpu_sys_ms` dropped by 37.5%).
   - Enabled adaptive `libwebp` multi-threading (`thread_level = 1` for ≥ 600k pixels) so `1536x864` uses internal threading while `768x432` and `960x540` avoid pthread wake overhead.
   - Wrapped the `ext-php-rs` entry point in `std::panic::catch_unwind` and forwarded custom Laravel `ImageInputValidator` limits via an optional 5th extension parameter.
2. **Anti-DNS-Rebinding SSRF & Sidecar Hardening (`rust/core/laravel-http/src/dns.rs`, `policy.rs`, `lib.rs`, `rust/sidecar/src/{auth.rs,main.rs,protocol.rs}`, `src/Sidecar/SidecarTransport.php`):**
   - Added `SafeDnsResolver` (`reqwest::dns::Resolve`) directly on `laravel-rust-client`'s HTTP transport to eliminate DNS-rebinding TOCTOU and duplicate DNS lookups.
   - Added request body size cap (`4 MiB`), URL credential redaction, fail-closed non-loopback TCP bind guard, atomic `umask(0o177)` Unix socket `0600` creation, per-connection auth failure cutoff (3 attempts), `Debug`/`__debugInfo()` secret redaction, and reusable 64 KiB sidecar I/O buffers.
3. **Release Artifacts & Verification:**
   - Added `CHANGELOG.md`, `composer.json` `homepage` and `scripts.test`, and expanded Rust and Pest tests.
   - Verified all Rust, PHP, and Laravel 13 tests, break-verified 5 security guards in a disposable proof copy, re-ran clean benchmarks, and passed `packagist-posting/bin/check --tag v0.1.0`.
