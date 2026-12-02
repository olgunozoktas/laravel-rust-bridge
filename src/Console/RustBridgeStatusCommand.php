<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Console;

use Illuminate\Console\Command;
use Olgun\RustBridge\BridgeManager;

final class RustBridgeStatusCommand extends Command
{
    protected $signature = 'rust-bridge:status {--no-probe : Skip connecting to live Rust sidecars}';

    protected $description = 'Display Laravel Rust Bridge settings, registered modules, and live sidecar health';

    public function handle(BridgeManager $bridge): int
    {
        $probe = ! (bool) $this->option('no-probe');
        $diag = $bridge->diagnostics(probeSidecar: $probe);

        $this->components->twoColumnDetail(
            'PHP runtime',
            sprintf('%s (%s, %s %s)', PHP_VERSION, PHP_ZTS ? 'ZTS' : 'NTS', PHP_OS_FAMILY, php_uname('m')),
        );
        $this->components->twoColumnDetail('Default native mode', $diag->configuredMode->value);
        $this->components->twoColumnDetail('Default sidecar endpoint', $diag->sidecarEndpoint);
        $this->components->twoColumnDetail('Default sidecar auth', $diag->sidecarAuthConfigured ? 'configured' : 'disabled');
        $this->components->twoColumnDetail('Default circuit breaker', $diag->circuitBreakerEnabled ? 'enabled' : 'disabled');

        $hasFailure = false;

        if (! $probe) {
            $this->components->twoColumnDetail('Default sidecar probe', 'skipped (--no-probe)');
        } elseif ($diag->sidecarHealth !== null) {
            /** @var list<string> $modules */
            $modules = is_array($diag->sidecarHealth['modules'] ?? null) ? $diag->sidecarHealth['modules'] : [];
            $this->components->twoColumnDetail(
                'Default sidecar probe',
                sprintf(
                    'OK (v%s, protocol %s, modules: %s)',
                    (string) ($diag->sidecarHealth['sidecar_version'] ?? 'unknown'),
                    (string) ($diag->sidecarHealth['protocol_version'] ?? '?'),
                    implode(', ', $modules),
                ),
            );
        } else {
            $hasFailure = true;
            $this->components->twoColumnDetail('Default sidecar probe', 'UNREACHABLE');
            if ($diag->sidecarError !== null) {
                $this->components->warn($diag->sidecarError);
            }
        }

        foreach ($diag->sidecars as $connection => $info) {
            $label = sprintf('Sidecar [%s]', $connection);
            if (! $probe) {
                $this->components->twoColumnDetail($label, sprintf('%s (probe skipped)', $info['endpoint']));
            } elseif ($info['health'] !== null) {
                /** @var list<string> $remoteModules */
                $remoteModules = is_array($info['health']['modules'] ?? null) ? $info['health']['modules'] : [];
                $this->components->twoColumnDetail(
                    $label,
                    sprintf(
                        'OK (%s, v%s, modules: %s)',
                        $info['endpoint'],
                        (string) ($info['health']['sidecar_version'] ?? 'unknown'),
                        implode(', ', $remoteModules),
                    ),
                );
            } else {
                $hasFailure = true;
                $this->components->twoColumnDetail($label, sprintf('UNREACHABLE (%s)', $info['endpoint']));
                if ($info['error'] !== null) {
                    $this->components->warn($info['error']);
                }
            }
        }

        $this->newLine();
        if ($diag->modules === []) {
            $this->components->twoColumnDetail('Registered Rust modules', 'none');
        } else {
            $this->components->twoColumnDetail('<fg=gray>Registered Rust modules</>', '<fg=gray>Status / Transport</>');
            foreach ($diag->modules as $module) {
                $label = $module->package !== null
                    ? sprintf('%s (%s)', $module->name, $module->package)
                    : $module->name;
                $this->components->twoColumnDetail(
                    $label,
                    sprintf('%s — %s', $module->status, $module->detail),
                );
            }
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}
