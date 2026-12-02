# Example Extension: `async-fanout` (100k Concurrent Tokio Tasks Sidecar)

This standalone example demonstrates how a second independent **Tokio sidecar daemon** (`laravel-rust-async-fanout-sidecar`) embeds the pure `laravel_rust_bridge_sidecar` library and plugs into Laravel `11–13` (PHP `8.2–8.6`) via `RustBridge::registerSidecarModule()`.

```mermaid
flowchart LR
    PHP["Laravel Controller / Job"]
    RPC["Single NDJSON RPC Frame"]
    Daemon["laravel-rust-async-fanout-sidecar"]
    Tokio["100,000 Concurrent Tokio Tasks (~368 B/job, ~48 MB RSS)"]
    Report["ConcurrentTaskReport DTO (~1.08s wall)"]

    PHP --> RPC --> Daemon --> Tokio --> Report
```

## Layout

- `rust/core/` (`bridge-async-fanout`): Spawns up to `250,000` concurrent Tokio async tasks and reports wall time, CPU time, and process RSS.
- `rust/sidecar/` (`laravel-rust-async-fanout-sidecar`): Standalone Tokio daemon binary registering `AsyncFanoutModule`.
- `src/`: Typed PHP contract (`ConcurrentTaskRunner`), DTO (`ConcurrentTaskReport`), sidecar adapter (`TokioConcurrentTaskRunner`), and `AsyncFanoutServiceProvider`.

## Build & Run the Sidecar

```bash
cargo build --release -p laravel-rust-async-fanout-sidecar
./target/release/laravel-rust-async-fanout-sidecar --listen tcp://127.0.0.1:7879
```

## Register in Laravel (11 / 12 / 13)

Register `Olgun\RustBridge\Examples\AsyncFanout\AsyncFanoutServiceProvider::class` in `bootstrap/providers.php`, point `rust_bridge.async_fanout.sidecar_connection` at your named sidecar (or `'default'`), and inject `ConcurrentTaskRunner`:

```php
use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;

$report = app(ConcurrentTaskRunner::class)->runSimulatedIoJobs(count: 100_000, delayMs: 1000);
```
