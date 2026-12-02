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
    |           fall back to the pure PHP implementation otherwise (and dispatch
    |           NativeFallbackTriggered once per process).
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
            'default_effort' => (int) env('RUST_BRIDGE_WEBP_EFFORT', 4),
            'limits' => [
                'max_input_bytes' => (int) env('RUST_BRIDGE_MAX_IMAGE_BYTES', 33_554_432),
                'max_source_width' => (int) env('RUST_BRIDGE_MAX_IMAGE_WIDTH', 16_384),
                'max_source_height' => (int) env('RUST_BRIDGE_MAX_IMAGE_HEIGHT', 16_384),
                'max_source_pixels' => (int) env('RUST_BRIDGE_MAX_IMAGE_PIXELS', 40_000_000),
                'max_variants' => (int) env('RUST_BRIDGE_MAX_IMAGE_VARIANTS', 16),
            ],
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
    | Security: set RUST_BRIDGE_SIDECAR_TOKEN in both Laravel and the sidecar
    | (--auth-token-env RUST_BRIDGE_SIDECAR_TOKEN) in production environments.
    |
    */
    'sidecar' => [
        'endpoint' => env('RUST_BRIDGE_SIDECAR_ENDPOINT', 'tcp://127.0.0.1:7878'),
        'auth_token' => env('RUST_BRIDGE_SIDECAR_TOKEN'),
        'connect_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_CONNECT_TIMEOUT', 2.0),
        'read_timeout_seconds' => (float) env('RUST_BRIDGE_SIDECAR_READ_TIMEOUT', 30.0),
        'persistent' => (bool) env('RUST_BRIDGE_SIDECAR_PERSISTENT', true),
        'circuit_breaker' => [
            'enabled' => (bool) env('RUST_BRIDGE_CIRCUIT_BREAKER', false),
            'failure_threshold' => (int) env('RUST_BRIDGE_CIRCUIT_FAILURE_THRESHOLD', 5),
            'cooldown_seconds' => (float) env('RUST_BRIDGE_CIRCUIT_COOLDOWN_SECONDS', 10.0),
        ],
        'http' => [
            'default_max_concurrency' => (int) env('RUST_BRIDGE_HTTP_MAX_CONCURRENCY', 16),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Additional Third-Party Sidecar Connections
    |--------------------------------------------------------------------------
    |
    | Third-party Composer packages shipping their own Rust Tokio sidecar daemon
    | speaking the Laravel Rust Bridge NDJSON RPC Protocol v1 can be configured
    | here (or registered programmatically via RustBridge::registerSidecar()).
    |
    | Example:
    | 'sidecars' => [
    |     'acme-search' => [
    |         'endpoint' => env('ACME_SEARCH_ENDPOINT', 'unix:///run/acme-search.sock'),
    |         'auth_token' => env('ACME_SEARCH_TOKEN'),
    |         'connect_timeout_seconds' => 2.0,
    |         'read_timeout_seconds' => 30.0,
    |         'persistent' => true,
    |         'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 5, 'cooldown_seconds' => 10.0],
    |     ],
    | ],
    |
    */
    'sidecars' => [],
];
