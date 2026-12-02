# Tokio Sidecar Optimization & Security Reference

Load this reference when building or optimizing a standalone Rust Tokio sidecar daemon for `olgunozoktas/laravel-rust-bridge`.

## 1. Embed `laravel_rust_bridge_sidecar` Directly

Depend on the pure library crate `laravel-rust-bridge-sidecar` (`rust/sidecar/`) rather than rewriting socket loops or framing logic:

```rust
use std::sync::Arc;
use std::time::Duration;

use laravel_rust_bridge_sidecar::{
    AuthGuard, ModuleFuture, ModuleRegistry, RpcError, ServerConfig, SidecarModule,
    serve_with_config,
};
use serde_json::{Value, json};

pub struct MyAsyncModule;

impl SidecarModule for MyAsyncModule {
    fn name(&self) -> &'static str {
        "my-async"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["run"]
    }

    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move {
            match action {
                "run" => Ok(json!({ "ok": true, "input": payload })),
                other => Err(RpcError {
                    code: "UNKNOWN_ACTION".to_owned(),
                    message: format!("unknown action `{other}`"),
                }),
            }
        })
    }
}
```

`serve_with_config(&config, registry).await` automatically provides:

- NDJSON RPC Wire Protocol v1 (`docs/protocol-v1.md`) and `system.health`
- Constant-time shared-secret authentication (`--auth-token-env`) with 3-attempt brute-force cutoff
- Fail-closed guard refusing non-loopback TCP binds without authentication
- Atomic `umask(0o177)` Unix socket creation (`0600`) with clean unlink on shutdown
- Bounded frame allocation (`AsyncReadExt::take(MAX_LINE_BYTES + 1)`), reusable 64 KiB buffers, connection semaphore, and idle timeout

## 2. High-Impact Performance Patterns

1. **Reuse one long-lived client inside the module struct:** Build `reqwest` / `laravel-rust-client` / gRPC channels once at startup and hold them in `Arc` inside your `SidecarModule` so TLS handshakes and HTTP keep-alive connections survive across PHP requests.
2. **Use Unix domain sockets on the same host:** Prefer `unix:///run/<app>/sidecar.sock` over TCP to avoid loopback TCP stack overhead and port exposure.
3. **Keep PHP `persistent: true`:** Persistent PHP stream sockets avoid reconnecting on every FPM request.
4. **Bound concurrency with `tokio::sync::Semaphore` or `buffer_unordered`:** Cap in-flight upstream requests (`max_concurrency`) so one spike cannot exhaust file descriptors or overwhelm downstream APIs.
5. **Batch fine-grained operations into one RPC frame:** Send one array of requests per RPC call (e.g., `send_batch`) instead of one RPC round trip per item.

## 3. Defense-in-Depth Security Controls

- **Secret redaction:** Implement custom `fmt::Debug` in Rust and `__debugInfo()` in PHP replacing tokens with `[REDACTED]`.
- **Outbound HTTP SSRF protection:** Whenever a sidecar performs outbound HTTP requests from PHP inputs:
  - Allow only `http` and `https` schemes.
  - Reject `\r`, `\n`, and `\0` in header names and values.
  - Install a custom `reqwest::dns::Resolve` (`SafeDnsResolver`) that resolves each hostname once and rejects loopback, RFC1918 private ranges, link-local / cloud metadata (`169.254.0.0/16`), CGNAT (`100.64.0.0/10`), ULA (`fc00::/7`), and IPv4-mapped private IPv6 (`::ffff:127.0.0.1`) before TCP connect.
  - Disable automatic HTTP redirects when private-network blocking or host allowlists are active.
  - Strip `user:pass@` credentials from URLs before returning responses or errors.
  - Enforce request and response byte limits.
- **First-party `laravel-rust` pinning:** Pin `laravel-rust = "=0.1.4"` with `default-features = false` (Rust `>= 1.99`) and verify documented public APIs before writing adapters.

## 4. Laravel Registration & Resilience

```php
$bridge->registerSidecar('my-async-daemon', new SidecarEndpointConfig(
    endpoint: (string) config('my_pkg.endpoint', 'unix:///run/laravel-rust-bridge/my-async.sock'),
    authToken: config('my_pkg.token'),
    connectTimeoutSeconds: 2.0,
    readTimeoutSeconds: 30.0,
    persistent: true,
    circuitBreakerEnabled: true,
    circuitBreakerFailureThreshold: 5,
    circuitBreakerCooldownSeconds: 10.0,
));

$bridge->registerSidecarModule(new SidecarModuleDefinition(
    name: 'my-async',
    factory: fn (Application $app, SidecarTransportInterface $transport) => new MyAsyncClient($transport),
    contract: MyAsyncContract::class,
    sidecarConnection: 'my-async-daemon',
    package: 'vendor/laravel-rust-my-async',
));
```

- Never register `"default"` with `registerSidecar()` (reserved for `config('rust_bridge.sidecar')`).
- Enable `circuitBreakerEnabled: true` in production: `CircuitBreakerTransport` trips only on transport/socket failures and never on application-level RPC validation errors (`INVALID_INPUT`).
- Keep automatic reconnect-and-retry disabled (`idempotent: false`, the default) for any write or non-idempotent RPC call so a dropped reused socket never executes a mutation twice. Pass `idempotent: true` only for safe read-only or repeatable calls (such as `system.health` or `GET`/`HEAD`/`OPTIONS` batches).
- In local tests, bind `tcp://127.0.0.1:0`, wait for `READY <endpoint>`, and set `NO_PROXY=127.0.0.1,localhost`.
