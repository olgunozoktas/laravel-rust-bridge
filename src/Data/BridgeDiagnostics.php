<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Native\NativeExtensionStatus;

final readonly class BridgeDiagnostics
{
    /**
     * @param  array<string, mixed>|null  $sidecarHealth
     * @param  array<string, int>  $imageLimits
     * @param  list<ModuleDiagnostic>  $modules
     * @param  array<string, array{endpoint: string, auth_configured: bool, circuit_breaker_enabled: bool, health: array<string, mixed>|null, error: string|null}>  $sidecars
     */
    public function __construct(
        public BackendMode $configuredMode,
        public string $activeImageBackend,
        public NativeExtensionStatus $nativeStatus,
        public string $sidecarEndpoint,
        public bool $sidecarAuthConfigured,
        public bool $circuitBreakerEnabled,
        public ?array $sidecarHealth,
        public ?string $sidecarError,
        public array $imageLimits,
        public array $modules = [],
        public array $sidecars = [],
    ) {}
}
