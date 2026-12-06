# Building a Third-Party Laravel + Rust Package (No Fork Needed)

`olgunozoktas/laravel-rust-bridge` is designed as a shared plugin platform. Third-party package authors can ship their own independent Rust extensions (`ext-php-rs`) or standalone Rust Tokio sidecar binaries in their own Composer packages and integrate seamlessly with any Laravel 13 application that installs `laravel-rust-bridge`.

Your package gets:
- Standardized `auto` / `native` / `php` backend selection and ABI compatibility verification
- Automatic `NativeFallbackTriggered` event reporting when a native extension is missing or mismatched
- Persistent, circuit-broken, authenticated `SidecarTransportInterface` connections
- Automatic container binding and live status reporting inside `php artisan rust-bridge:status`

---

## Option 1: Third-Party Native Extension Package (`ext-php-rs`)

Suppose you publish a standalone package `acme/laravel-rust-markdown` backed by your own compiled PHP 8.4 extension (`acme_markdown.so` / `libacme_markdown.dylib`).

### Step 1: Export Version, ABI, and Feature Functions in Rust

```rust
use ext_php_rs::prelude::*;
use std::panic::{AssertUnwindSafe, catch_unwind};

pub const ABI_VERSION: i64 = 1;

#[php_function]
pub fn acme_markdown_version() -> &'static str {
    env!("CARGO_PKG_VERSION")
}

#[php_function]
pub fn acme_markdown_abi_version() -> i64 {
    ABI_VERSION
}

#[php_function]
pub fn acme_markdown_to_html(markdown: String) -> PhpResult<String> {
    catch_unwind(AssertUnwindSafe(|| my_markdown_crate::to_html(&markdown)))
        .map_err(|_| PhpException::from_message("PROCESSING_ERROR: rust panic".to_owned()))
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .name("acme_markdown")
        .function(wrap_function!(acme_markdown_version))
        .function(wrap_function!(acme_markdown_abi_version))
        .function(wrap_function!(acme_markdown_to_html))
}
```

### Step 2: Register Your Module in Your Package's ServiceProvider

Require `"olgunozoktas/laravel-rust-bridge": "^0.2"` in your package's `composer.json` and register your extension in `boot()` (see `examples/image-variants/src/ImageVariantsServiceProvider.php` for a full working reference):

```php
<?php

namespace Acme\RustMarkdown;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;

final class MarkdownServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RustBridge::registerNativeModule(new NativeModuleDefinition(
            name: 'acme-markdown',
            extension: NativeExtensionSpec::forExtension(
                extensionName: 'acme_markdown',
                expectedAbiVersion: 1,
                requiredFunctions: ['acme_markdown_to_html'],
            ),
            nativeFactory: fn (Application $app, NativeExtensionDetector $detector) => new NativeMarkdownRenderer($detector),
            fallbackFactory: fn (Application $app) => new PurePhpMarkdownRenderer(),
            contract: MarkdownRenderer::class,
            mode: fn (Application $app) => (string) $app->make('config')->get('acme_markdown.backend', 'auto'),
            package: 'acme/laravel-rust-markdown',
        ));
    }
}
```

Any Laravel application that installs your package can now inject `MarkdownRenderer` directly into controllers, services, or Horizon jobs—and `php artisan rust-bridge:status` automatically displays `acme-markdown (acme/laravel-rust-markdown)` with its live ABI status!

---

## Option 2: Third-Party Standalone Tokio Sidecar Package

Suppose you publish `acme/laravel-rust-search` backed by an async Rust search daemon.

### Step 1: Build Your Sidecar Using `laravel_rust_bridge_sidecar` (or Protocol v1)

Depend on `laravel-rust-bridge-sidecar` as a Rust library (or implement [docs/protocol-v1.md](protocol-v1.md) directly):

```rust
use std::sync::Arc;
use std::time::Duration;

use laravel_rust_bridge_sidecar::{
    AuthGuard, ModuleFuture, ModuleRegistry, RpcError, ServerConfig, SidecarModule,
    serve_with_config,
};
use serde_json::{Value, json};

struct SearchModule;

impl SidecarModule for SearchModule {
    fn name(&self) -> &'static str { "acme-search" }
    fn actions(&self) -> &'static [&'static str] { &["query"] }

    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move {
            match action {
                "query" => Ok(json!({ "hits": [], "echo": payload })),
                other => Err(RpcError {
                    code: "UNKNOWN_ACTION".to_owned(),
                    message: format!("unknown action `{other}`"),
                }),
            }
        })
    }
}

#[tokio::main]
async fn main() -> std::io::Result<()> {
    let auth = std::env::var("ACME_SEARCH_TOKEN")
        .map(AuthGuard::with_token)
        .unwrap_or_else(|_| AuthGuard::disabled());

    let registry = Arc::new(ModuleRegistry::new(auth, json!({})).register(SearchModule));
    let config = ServerConfig {
        listen: "unix:///run/acme-search.sock".to_owned(),
        allow_unauthenticated_network: false,
        max_connections: 256,
        idle_timeout: Duration::from_secs(60),
    };

    serve_with_config(&config, registry).await
}
```

Your daemon automatically inherits constant-time auth, fail-closed non-loopback TCP guards, atomic `0600` Unix socket creation, bounded NDJSON frame limits, connection semaphores, idle timeouts, and `system.health`.

A module that keeps a shared resource for its reply (for example a memory budget for the bytes in the reply) can also implement `handle_held`. It returns the result and a `ReplyHold`; the server drops the hold after it has written the reply frame. The default `handle_held` calls `handle` and holds nothing, so a module with only `handle` needs no change. The `laravel-http` example uses it for its process-wide response byte budget.

### Step 2: Register the Named Sidecar and Module in Laravel

```php
<?php

namespace Acme\RustSearch;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;

final class SearchServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RustBridge::registerSidecar('acme-search', new SidecarEndpointConfig(
            endpoint: (string) config('acme_search.endpoint', 'unix:///run/acme-search.sock'),
            authToken: config('acme_search.token'),
            circuitBreakerEnabled: true,
        ));

        RustBridge::registerSidecarModule(new SidecarModuleDefinition(
            name: 'acme-search',
            factory: fn (Application $app, SidecarTransportInterface $transport) => new RustSearchClient($transport),
            contract: FullTextSearch::class,
            sidecarConnection: 'acme-search',
            package: 'acme/laravel-rust-search',
        ));
    }
}
```

Applications can also configure or override named sidecars directly in `config/rust_bridge.php` under `'sidecars' => ['acme-search' => [...]]`.

#### Many calls in one round trip (`callMany()`)

`SidecarTransport` and `CircuitBreakerTransport` also implement `SidecarPipelineInterface`. `callMany()` writes many frames on one connection and reads the replies after them, so a batch of N calls costs about one round trip ([benchmarks §5](benchmarks.md#5-sidecar-pipelining-call-vs-callmany)):

```php
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Data\SidecarCall;

if ($this->transport instanceof SidecarPipelineInterface) {
    $replies = $this->transport->callMany(array_map(
        fn (string $query): SidecarCall => new SidecarCall('acme-search', 'search', ['query' => $query]),
        $queries,
    ));

    foreach ($replies as $reply) {
        $hits[] = $reply->isOk() ? $reply->result() : [];   // result() throws the error of a failed call
    }
}
```

- You get one `SidecarReply` per call, in the same order. A failed call does not hide the results of the other calls.
- `callMany()` throws only before it sends a frame: a payload that cannot be encoded, an open circuit breaker, or no connection.
- After a timeout or a closed connection, each later call of the batch gets a failed reply: the sidecar may have run it. The batch is sent again only with `idempotent: true`, and only when a reused connection closed before the first reply.
