<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default Native Extension (ext-php-rs) Mode
    |--------------------------------------------------------------------------
    |
    | Default backend policy used by native Rust modules unless a module
    | configures its own backend mode:
    | - "auto": Use the native Rust extension when loaded and ABI-compatible;
    |           fall back to the module's PHP implementation otherwise and
    |           dispatch NativeFallbackTriggered once per extension.
    | - "native": Require the native Rust extension and throw a descriptive
    |             NativeExtensionException if missing or incompatible.
    | - "php": Always use the module's pure PHP fallback implementation.
    |
    */
    'native' => [
        'backend' => env('RUST_BRIDGE_NATIVE_BACKEND', 'auto'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Long-Lived Tokio Sidecar Connection
    |--------------------------------------------------------------------------
    |
    | Out-of-process Rust modules speaking the Laravel Rust Bridge NDJSON RPC
    | Protocol v1 connect to this default sidecar unless they specify a named
    | sidecar connection under `sidecars`.
    |
    | Security: set RUST_BRIDGE_SIDECAR_TOKEN in both Laravel and the sidecar
    | (--auth-token-env RUST_BRIDGE_SIDECAR_TOKEN) in production environments.
    |
    | Speed: on one host, a unix:///path.sock endpoint halves the round trip of
    | a small call compared with tcp://127.0.0.1 (docs/benchmarks.md section 4).
    |
    */
    'sidecar' => [
        'endpoint' => env('RUST_BRIDGE_SIDECAR_ENDPOINT', 'tcp://127.0.0.1:7878'),
        'auth_token' => env('RUST_BRIDGE_SIDECAR_TOKEN'),
        'connect_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_CONNECT_TIMEOUT', 2.0),
        'read_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_READ_TIMEOUT', 30.0),
        'persistent' => (bool) env('RUST_BRIDGE_SIDECAR_PERSISTENT', true),
        // Largest accepted response line in bytes (default 16 MiB); a longer line closes the connection.
        'max_response_bytes' => (int) env('RUST_BRIDGE_SIDECAR_MAX_RESPONSE_BYTES', 16 * 1024 * 1024),
        // Maximum number of calls accepted in a single pipelined callMany() batch (default 256).
        'max_batch_calls' => (int) env('RUST_BRIDGE_SIDECAR_MAX_BATCH_CALLS', 256),
        // Aggregate response byte limit across all replies of a single pipelined callMany() batch (default 64 MiB).
        'max_batch_response_bytes' => (int) env('RUST_BRIDGE_SIDECAR_MAX_BATCH_RESPONSE_BYTES', 64 * 1024 * 1024),
        'circuit_breaker' => [
            'enabled' => (bool) env('RUST_BRIDGE_CIRCUIT_BREAKER', false),
            'failure_threshold' => (int) env('RUST_BRIDGE_CIRCUIT_FAILURE_THRESHOLD', 5),
            'cooldown_seconds' => (float) env('RUST_BRIDGE_CIRCUIT_COOLDOWN_SECONDS', 10.0),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Named Sidecar Connections (Third-Party & Standalone Rust Daemons)
    |--------------------------------------------------------------------------
    |
    | Register any number of independent Rust Tokio sidecar daemons speaking
    | NDJSON RPC Protocol v1 here or programmatically via
    | RustBridge::registerSidecar().
    |
    | Example:
    | 'sidecars' => [
    |     'laravel-http' => [
    |         'endpoint' => env('LARAVEL_RUST_HTTP_SIDECAR', 'unix:///run/laravel-rust-http.sock'),
    |         'auth_token' => env('LARAVEL_RUST_HTTP_TOKEN'),
    |         'max_response_bytes' => 16 * 1024 * 1024,
    |         'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 5, 'cooldown_seconds' => 10.0],
    |     ],
    | ],
    |
    */
    'sidecars' => [],
];
