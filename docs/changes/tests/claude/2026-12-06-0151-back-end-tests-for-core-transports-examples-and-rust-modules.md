# Back-end tests for core, transports, examples and Rust modules

Date: 2026-12-06 01:51 +0200. Agent: claude.

- **What changed:** 13 new Pest files in `tests/Feature/` (123 tests) cover `BackendMode`, the exception factories,
  `NativeExtensionDetector`, `NativeExtensionRegistry`, the native and sidecar module definitions, `SidecarManager`
  and `SidecarEndpointConfig`, `rust-bridge:status` exit codes, the `SidecarTransport` error paths,
  `CircuitBreakerTransport`, `BridgeManager`, and the laravel-http, image-variants and async-fanout example data
  classes. New helpers: `tests/Support/RecordingTransport.php` (a queue fake transport) and
  `tests/Support/Endpoints.php`. `tests/Support/scripted_sidecar.php` has new actions (`rpc_error`, `no_result`,
  `scalar`, `malformed`, `close`, `slow`, `echo`, `health`). 34 new Rust tests in 6 files cover sidecar dispatch
  (`rust/sidecar/src/protocol/tests.rs`), image limits and variant order
  (`examples/image-variants/rust/core/src/limits/tests.rs`, `pool/tests.rs`), outbound policy edges
  (`examples/laravel-http/rust/core/src/policy/edge_tests.rs`), and both sidecar adapters (`module/tests.rs`).
- **The command:** PHP, one file: `php vendor/bin/pest tests/Feature/<File>.php`. Rust, one crate:
  `cargo test --release -p <crate> --lib <module>::tests` (for a sidecar binary: `--bin <binary> module::tests`).
- **When to run it:** after a change to the class or module that a file covers, and at a merge.
- **What it must never do:** send a network request (every test uses loopback or a closed local port), share one
  scripted sidecar between two open transports (the stub serves one connection at a time), or declare the global
  function `scriptedSidecar()` again outside `SidecarTransportHardeningTest.php`.
