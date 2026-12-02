# Example Extension: `laravel-http` (First-Party `laravel-rust =0.1.4` Tokio Sidecar)

This standalone example demonstrates how an independent **long-lived Tokio sidecar daemon** powered by official first-party **`laravel-rust = "=0.1.4"`** (`laravel-rust-client`) integrates with `olgunozoktas/laravel-rust-bridge` across any PHP `8.2–8.6` / Laravel `11–13` app through `RustBridge::registerSidecarModule()`.

```mermaid
sequenceDiagram
    participant PHP as Laravel Service
    participant Sock as SidecarTransport (Unix / TCP)
    participant Daemon as laravel-rust-http-sidecar
    participant Policy as OutboundHttpPolicy + SafeDnsResolver
    participant APIs as Upstream Services

    PHP->>Sock: sendBatch([req1, req2, req3], maxConcurrency)
    Sock->>Daemon: NDJSON Frame + Auth Token
    Daemon->>Policy: Validate schemes, headers, DNS IPs
    Policy->>APIs: Concurrent pooled requests (laravel-rust 0.1.4)
    APIs-->>Daemon: Parallel responses
    Daemon-->>Sock: Typed HttpBatchResult JSON
    Sock-->>PHP: HttpBatchResult DTO
```

## Layout

- `rust/core/` (`bridge-laravel-http`): Concurrent batched HTTP execution on `laravel-rust = "=0.1.4"` with anti-DNS-rebinding `SafeDnsResolver`, `OutboundHttpPolicy`, URL credential redaction, and response body caps.
- `rust/sidecar/` (`laravel-rust-http-sidecar`): Standalone Tokio daemon binary embedding the pure `laravel_rust_bridge_sidecar` RPC server library and registering `LaravelHttpModule`.
- `src/`: Typed PHP contract (`ConcurrentHttpClient`), readonly DTOs (`HttpBatchRequest`, `HttpBatchResponse`, `HttpBatchResult`), sidecar adapter (`LaravelRustHttpClient`), and `LaravelHttpServiceProvider`.

## Build & Run the Sidecar

```bash
cargo build --release -p laravel-rust-http-sidecar

# Local development
./target/release/laravel-rust-http-sidecar --listen tcp://127.0.0.1:7878

# Hardened production
export RUST_BRIDGE_SIDECAR_TOKEN="replace-with-high-entropy-secret"
./target/release/laravel-rust-http-sidecar \
  --listen unix:///run/laravel-rust-bridge/http-sidecar.sock \
  --auth-token-env RUST_BRIDGE_SIDECAR_TOKEN \
  --block-private-networks \
  --allowed-hosts api.example.com
```

## Register in Laravel (11 / 12 / 13)

Register `Olgun\RustBridge\Examples\LaravelHttp\LaravelHttpServiceProvider::class` in `bootstrap/providers.php`, then inject `ConcurrentHttpClient`:

```php
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;

$result = app(ConcurrentHttpClient::class)->sendBatch([
    HttpBatchRequest::get('catalog', 'https://internal.service/catalog'),
    HttpBatchRequest::get('pricing', 'https://internal.service/pricing'),
], maxConcurrency: 8);
```
