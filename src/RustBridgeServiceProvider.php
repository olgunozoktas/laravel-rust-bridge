<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\Console\RustBridgeStatusCommand;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;

final class RustBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rust_bridge.php', 'rust_bridge');

        $this->app->singleton(NativeExtensionRegistry::class, function (Application $app): NativeExtensionRegistry {
            return new NativeExtensionRegistry($app);
        });

        $this->app->singleton(SidecarManager::class, function (Application $app): SidecarManager {
            return new SidecarManager($app);
        });

        $this->app->singleton(SidecarTransport::class, function (Application $app): SidecarTransport {
            /** @var ConfigRepository $config */
            $config = $app->make('config');
            $rawToken = $config->get('rust_bridge.sidecar.auth_token');
            $authToken = is_string($rawToken) && trim($rawToken) !== '' ? $rawToken : null;

            return new SidecarTransport(
                endpoint: (string) $config->get('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878'),
                connectTimeoutSeconds: (float) $config->get('rust_bridge.sidecar.connect_timeout_seconds', 2.0),
                readTimeoutSeconds: (float) $config->get('rust_bridge.sidecar.read_timeout_seconds', 30.0),
                persistent: (bool) $config->get('rust_bridge.sidecar.persistent', true),
                authToken: $authToken,
                maxResponseBytes: (int) $config->get('rust_bridge.sidecar.max_response_bytes', SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES),
                maxBatchCalls: (int) $config->get('rust_bridge.sidecar.max_batch_calls', SidecarTransport::DEFAULT_MAX_BATCH_CALLS),
            );
        });

        $this->app->singleton(CircuitBreakerTransport::class, function (Application $app): CircuitBreakerTransport {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new CircuitBreakerTransport(
                inner: $app->make(SidecarTransport::class),
                failureThreshold: (int) $config->get('rust_bridge.sidecar.circuit_breaker.failure_threshold', 5),
                cooldownSeconds: (float) $config->get('rust_bridge.sidecar.circuit_breaker.cooldown_seconds', 10.0),
            );
        });

        $resolveActiveTransport = function (Application $app): SidecarPipelineInterface {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            if ((bool) $config->get('rust_bridge.sidecar.circuit_breaker.enabled', false)) {
                return $app->make(CircuitBreakerTransport::class);
            }

            return $app->make(SidecarTransport::class);
        };

        $this->app->bind(SidecarTransportInterface::class, $resolveActiveTransport);
        $this->app->bind(SidecarPipelineInterface::class, $resolveActiveTransport);

        $this->app->singleton(BridgeManager::class, function (Application $app): BridgeManager {
            return new BridgeManager(
                app: $app,
                nativeExtensions: $app->make(NativeExtensionRegistry::class),
                sidecars: $app->make(SidecarManager::class),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/rust_bridge.php' => $this->app->configPath('rust_bridge.php'),
            ], 'rust-bridge-config');

            $this->commands([
                RustBridgeStatusCommand::class,
            ]);
        }

        if ($this->app->bound('events')) {
            $events = $this->app->make('events');

            $flushResolved = function (mixed $event = null): void {
                $containers = [$this->app];
                if (is_object($event) && isset($event->sandbox) && $event->sandbox instanceof Application && $event->sandbox !== $this->app) {
                    $containers[] = $event->sandbox;
                }

                foreach ($containers as $container) {
                    if ($container->resolved(BridgeManager::class)) {
                        $container->make(BridgeManager::class)->flushResolvedModules();
                    }
                }
            };

            // String-named Octane lifecycle hooks avoid a hard dependency on laravel/octane.
            $events->listen('Laravel\Octane\Events\RequestTerminated', $flushResolved);
            $events->listen('Laravel\Octane\Events\TaskTerminated', $flushResolved);
            $events->listen('Laravel\Octane\Events\TickTerminated', $flushResolved);

            $events->listen('Laravel\Octane\Events\WorkerStopping', function (mixed $event = null) use ($flushResolved): void {
                if ($this->app->resolved(SidecarManager::class)) {
                    $this->app->make(SidecarManager::class)->disconnectAll();
                } else {
                    $defaultConcrete = null;
                    if ($this->app->resolved(SidecarTransport::class)) {
                        $defaultConcrete = $this->app->make(SidecarTransport::class);
                        $defaultConcrete->disconnect();
                    }
                    if ($this->app->resolved(SidecarTransportInterface::class)) {
                        $custom = $this->app->make(SidecarTransportInterface::class);
                        if ($custom !== $defaultConcrete) {
                            $custom->disconnect();
                        }
                    }
                }

                $flushResolved($event);
            });
        }
    }
}
