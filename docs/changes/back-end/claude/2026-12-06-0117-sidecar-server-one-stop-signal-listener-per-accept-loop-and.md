# Sidecar server and PHP transport: stop signal, no split lock, named `max_response_bytes`, round-trip benchmark

Date: 2026-12-06 01:17 +0200. Agent: claude.

- **What changed:**
  - `rust/sidecar/src/server.rs`: the TCP and Unix accept loops make one pinned `SIGINT`/`SIGTERM` future before the
    loop. Before, each loop pass made a new one, so a signal between two passes could be lost.
  - `rust/sidecar/src/server.rs`: `handle_connection` reads and writes through one `BufReader` that owns the stream,
    in place of `tokio::io::split` (a lock on each read and write). A connection runs its requests one after another.
  - `src/Data/SidecarEndpointConfig.php`: new `maxResponseBytes` field (array key `max_response_bytes`, default
    16 MiB). `src/Sidecar/SidecarManager.php` passes it to `SidecarTransport` for named sidecars.
  - `src/BridgeManager.php`: `module()` reuses one immutable `BridgeContext`.
  - `benchmarks/run_sidecar_rtt_bench.php` (new) and `tests/Support/ProcessHelper.php::pid()`: round-trip benchmark,
    TCP loopback against a Unix socket.
  - Docs: `docs/benchmarks.md` §4, `docs/building-the-extension.md`, the `config/rust_bridge.php` comment,
    `CHANGELOG.md` `[Unreleased]`.
- **The command:**
  1. `cargo build --release -p laravel-rust-async-fanout-sidecar`
  2. `php benchmarks/run_sidecar_rtt_bench.php --iterations=100000`
  3. Optional: `TOKIO_WORKER_THREADS=2 php benchmarks/run_sidecar_rtt_bench.php` to measure with fewer Tokio threads.
- **When to run it:** after a change to `rust/sidecar/src/server.rs`, `src/Sidecar/SidecarTransport.php` or the
  protocol, to compare the round trip with the numbers in `docs/benchmarks.md` §4.
- **What it must never do:** run against a production sidecar (it starts its own sidecar on `tcp://127.0.0.1:0` and
  on `unix://target/rtt-<pid>.sock`); write its JSON (`--json-out`) into a tracked file without a review of the
  numbers.
