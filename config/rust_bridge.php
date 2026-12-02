<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Native Extension (ext-php-rs) Settings
    |--------------------------------------------------------------------------
    |
    | Supported modes:
    | - "auto": Use the native Rust extension when loaded and ABI-compatible;
    |           fall back to the pure PHP implementation otherwise.
    | - "native": Require the native Rust extension and throw a descriptive
    |             NativeExtensionException if it is missing or incompatible.
    | - "php": Always use the pure PHP fallback implementation.
    |
    */
    'native' => [
        'backend' => env('RUST_BRIDGE_NATIVE_BACKEND', 'auto'),
        'extension' => 'laravel_rust_bridge',
        'expected_abi_version' => 1,
        'image_variants' => [
            'default_widths' => [768, 960, 1536],
            'default_quality' => 80,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Long-Lived Tokio Sidecar Settings
    |--------------------------------------------------------------------------
    |
    | Modules that need a long-lived async Tokio runtime (such as the first-party
    | Laravel Rust HTTP client) run inside the `laravel-rust-bridge-sidecar`
    | daemon and speak NDJSON over TCP or a Unix domain socket.
    |
    */
    'sidecar' => [
        'endpoint' => env('RUST_BRIDGE_SIDECAR_ENDPOINT', 'tcp://127.0.0.1:7878'),
        'connect_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_CONNECT_TIMEOUT', 2.0),
        'read_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_READ_TIMEOUT', 30.0),
        'persistent' => (bool) env('RUST_BRIDGE_SIDECAR_PERSISTENT', true),
        'http' => [
            'default_max_concurrency' => (int) env('RUST_BRIDGE_HTTP_MAX_CONCURRENCY', 16),
        ],
    ],
];
