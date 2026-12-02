<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Console;

use Illuminate\Console\Command;
use Olgun\RustBridge\BridgeManager;

final class RustBridgeStatusCommand extends Command
{
    protected $signature = 'rust-bridge:status {--no-probe : Skip connecting to the live Rust sidecar}';

    protected $description = 'Display Laravel Rust Bridge native extension, sidecar health, and security settings';

    public function handle(BridgeManager $bridge): int
    {
        $probe = ! (bool) $this->option('no-probe');
        $diag = $bridge->diagnostics(probeSidecar: $probe);

        $this->components->twoColumnDetail('Configured native mode', $diag->configuredMode->value);
        $this->components->twoColumnDetail('Active image backend', $diag->activeImageBackend);
        $this->components->twoColumnDetail(
            'Native extension',
            $diag->nativeStatus->loaded
                ? sprintf(
                    'loaded (v%s, ABI %s / expected %d, %s)',
                    $diag->nativeStatus->version ?? 'unknown',
                    (string) ($diag->nativeStatus->abiVersion ?? 'n/a'),
                    $diag->nativeStatus->expectedAbiVersion,
                    $diag->nativeStatus->compatible ? 'compatible' : 'INCOMPATIBLE',
                )
                : 'not loaded',
        );

        $this->components->twoColumnDetail(
            'Image security limits',
            sprintf(
                'max %d MiB, max %d MP, max %d variants',
                (int) round($diag->imageLimits['max_input_bytes'] / (1024 * 1024)),
                (int) round($diag->imageLimits['max_source_pixels'] / 1_000_000),
                $diag->imageLimits['max_variants'],
            ),
        );

        $this->components->twoColumnDetail('Sidecar endpoint', $diag->sidecarEndpoint);
        $this->components->twoColumnDetail('Sidecar auth token', $diag->sidecarAuthConfigured ? 'configured' : 'disabled');
        $this->components->twoColumnDetail('Sidecar circuit breaker', $diag->circuitBreakerEnabled ? 'enabled' : 'disabled');

        if (! $probe) {
            $this->components->twoColumnDetail('Sidecar live probe', 'skipped (--no-probe)');

            return self::SUCCESS;
        }

        if ($diag->sidecarHealth !== null) {
            /** @var list<string> $modules */
            $modules = is_array($diag->sidecarHealth['modules'] ?? null) ? $diag->sidecarHealth['modules'] : [];
            $this->components->twoColumnDetail(
                'Sidecar live probe',
                sprintf(
                    'OK (v%s, protocol %s, modules: %s)',
                    (string) ($diag->sidecarHealth['sidecar_version'] ?? 'unknown'),
                    (string) ($diag->sidecarHealth['protocol_version'] ?? '?'),
                    implode(', ', $modules),
                ),
            );

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Sidecar live probe', 'UNREACHABLE');
        if ($diag->sidecarError !== null) {
            $this->components->warn($diag->sidecarError);
        }

        return self::FAILURE;
    }
}
