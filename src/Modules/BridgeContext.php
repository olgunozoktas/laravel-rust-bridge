<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Modules;

use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;

/**
 * Immutable Mediator context passed into RustModuleDefinition::resolve() and diagnose().
 *
 * Gives module definitions controlled access to extension detectors, sidecar transports,
 * and pre-probed sidecar health snapshots without coupling modules back to BridgeManager.
 */
final readonly class BridgeContext
{
    /**
     * @param  array<string, mixed>|null  $defaultSidecarHealth
     * @param  array<string, array{endpoint: string, auth_configured: bool, circuit_breaker_enabled: bool, health: array<string, mixed>|null, error: string|null}>  $namedSidecars
     */
    public function __construct(
        public NativeExtensionRegistry $nativeExtensions,
        public SidecarManager $sidecars,
        public bool $probeSidecars = false,
        public ?array $defaultSidecarHealth = null,
        public array $namedSidecars = [],
    ) {}

    /**
     * Returns the pre-probed `system.health` payload for a named sidecar connection (or "default").
     *
     * @return array<string, mixed>|null
     */
    public function sidecarHealth(string $connection): ?array
    {
        if ($connection === 'default') {
            return $this->defaultSidecarHealth;
        }

        return $this->namedSidecars[$connection]['health'] ?? null;
    }
}
