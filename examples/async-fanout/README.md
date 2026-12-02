# Example Extension: `async-fanout` (100k Concurrent Tokio Tasks Sidecar)

This standalone example demonstrates how a second independent **Tokio sidecar daemon** (`laravel-rust-async-fanout-sidecar`) embeds the pure `laravel_rust_bridge_sidecar` library and plugs into Laravel 13 via `RustBridge::registerSidecarModule()`.

## Layout

- `rust/core/` (`bridge-async-fanout`): Spawns up to `250,000` concurrent Tokio async tasks and reports wall time, CPU time, and process RSS.
- `rust/sidecar/` (`laravel-rust-async-fanout-sidecar`): Standalone Tokio daemon binary registering `AsyncFanoutModule`.
- `src/`: Typed PHP contract (`ConcurrentTaskRunner`), DTO (`ConcurrentTaskReport`), sidecar adapter (`TokioConcurrentTaskRunner`), and `AsyncFanoutServiceProvider`.

## Build & Run the Sidecar

```bash
cargo build --release -p laravel-rust-async-fanout-sidecar
./target/release/laravel-rust-async-fanout-sidecar --listen tcp://127.0.0.1:7879
```

## Register in Laravel 13

Register `Olgun\RustBridge\Examples\AsyncFanout\AsyncFanoutServiceProvider::class` in `bootstrap/providers.php`, point `rust_bridge.async_fanout.sidecar_connection` at your named sidecar (or `'default'`), and inject `ConcurrentTaskRunner`:

```php
use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;

$report = app(ConcurrentTaskRunner::class)->runSimulatedIoJobs(count: 100_000, delayMs: 1000);
```
