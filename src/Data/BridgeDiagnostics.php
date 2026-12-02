<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use Olgun\RustBridge\Enums\BackendMode;

/**
 * Runtime diagnostics snapshot for the pure Laravel Rust Bridge core, all configured
 * sidecar daemons, and every registered native or sidecar Rust module.
 */
final readonly class BridgeDiagnostics
{
    /**
     * @param  array<string, mixed>|null  $sidecarHealth
     * @param  list<ModuleDiagnostic>  $modules
     * @param  array<string, array{endpoint: string, auth_configured: bool, circuit_breaker_enabled: bool, health: array<string, mixed>|null, error: string|null}>  $sidecars
     */
    public function __construct(
        public BackendMode $configuredMode,
        public string $sidecarEndpoint,
        public bool $sidecarAuthConfigured,
        public bool $circuitBreakerEnabled,
        public ?array $sidecarHealth,
        public ?string $sidecarError,
        public array $modules = [],
        public array $sidecars = [],
    ) {}
}
