<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Olgun\RustBridge\Console\RustBridgeStatusCommand;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Support\ContainerInspector;

final class RustBridgeServiceProvider extends ServiceProvider
{
    /** @var list<class-string> */
    private const TRANSPORT_ABSTRACTS = [
        SidecarTransport::class,
        CircuitBreakerTransport::class,
        SidecarTransportInterface::class,
        SidecarPipelineInterface::class,
    ];

    private ?\Closure $defaultInterfaceBinding = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rust_bridge.php', 'rust_bridge');

        $this->app->singleton(NativeExtensionRegistry::class, function (Application $app): NativeExtensionRegistry {
            return new NativeExtensionRegistry($app);
        });

        $this->defaultInterfaceBinding = function (Application $app): SidecarTransportInterface {
            if ($app !== $this->app) {
                $manager = $this->app->make(SidecarManager::class);
                if (ContainerInspector::hasAnyExtenders($app, SidecarTransportInterface::class)) {
                    return $manager->resolveSandboxDefaultBaseTransport($app);
                }

                return $manager->connection('default', $app);
            }

            /** @var ConfigRepository $config */
            $config = $app->make('config');

            if ((bool) $config->get('rust_bridge.sidecar.circuit_breaker.enabled', false)) {
                return $app->make(CircuitBreakerTransport::class);
            }

            return $app->make(SidecarTransport::class);
        };

        $defaultBinding = $this->defaultInterfaceBinding;

        $this->app->singleton(SidecarManager::class, function (Application $app) use ($defaultBinding): SidecarManager {
            return new SidecarManager($app, $defaultBinding);
        });

        $this->app->singleton(SidecarTransport::class, function (Application $app): SidecarTransportInterface {
            if ($app !== $this->app
                && ! ContainerInspector::hasDistinctBinding($app, $this->app, SidecarTransport::class)
                && ! ContainerInspector::hasAnyExtenders($app, SidecarTransport::class)
                && ! $this->hasDistinctSandboxOverride($app, CircuitBreakerTransport::class)
                && $this->sandboxMatchesRootDefaultConfig($app)) {
                return $this->app->make(SidecarTransport::class);
            }

            return $this->buildSidecarTransport($app);
        });

        $this->app->singleton(CircuitBreakerTransport::class, function (Application $app): SidecarTransportInterface {
            if ($app !== $this->app
                && ! $this->hasDistinctSandboxOverride($app, SidecarTransport::class)
                && ! ContainerInspector::hasAnyExtenders($app, SidecarTransport::class)
                && ! ContainerInspector::hasDistinctBinding($app, $this->app, CircuitBreakerTransport::class)
                && ! ContainerInspector::hasAnyExtenders($app, CircuitBreakerTransport::class)
                && $this->sandboxMatchesRootDefaultConfig($app)) {
                return $this->app->make(CircuitBreakerTransport::class);
            }

            /** @var ConfigRepository $config */
            $config = $app->make('config');

            // When building a sandbox-isolated CircuitBreakerTransport, use the sandbox's own
            // SidecarTransport override/extender if present; otherwise construct a fresh sandbox-isolated
            // inner SidecarTransport directly so RequestTerminated teardown NEVER closes root's socket.
            $inner = ($app !== $this->app
                && ! $this->hasDistinctSandboxOverride($app, SidecarTransport::class)
                && ! ContainerInspector::hasAnyExtenders($app, SidecarTransport::class))
                ? $this->buildSidecarTransport($app)
                : $app->make(SidecarTransport::class);

            return new CircuitBreakerTransport(
                inner: $inner,
                failureThreshold: (int) $config->get('rust_bridge.sidecar.circuit_breaker.failure_threshold', 5),
                cooldownSeconds: (float) $config->get('rust_bridge.sidecar.circuit_breaker.cooldown_seconds', 10.0),
            );
        });

        $this->app->bind(SidecarTransportInterface::class, $this->defaultInterfaceBinding);

        // Track any sandbox-isolated transport returned from `$sandbox->make(SidecarTransportInterface::class)`
        // (including instances produced by `$sandbox->extend(SidecarTransportInterface::class, ...)`) so
        // `RequestTerminated` always disconnects them without ever touching root's live transports.
        $this->app->resolving(SidecarTransportInterface::class, function (mixed $resolved, Application $app): void {
            if ($app === $this->app || ! $resolved instanceof SidecarTransportInterface) {
                return;
            }

            foreach (self::TRANSPORT_ABSTRACTS as $abstract) {
                if (ContainerInspector::sharedInstance($this->app, $abstract) === $resolved) {
                    return;
                }
            }

            $manager = $this->app->make(SidecarManager::class);
            if ($manager->consumePendingRootBackedResolution($app)) {
                return;
            }

            $manager->trackSandboxTransport($app, $resolved);
        });

        $this->app->bind(SidecarPipelineInterface::class, static function (Application $app): SidecarPipelineInterface {
            $transport = $app->make(SidecarTransportInterface::class);

            if (! $transport instanceof SidecarPipelineInterface) {
                throw SidecarTransportException::invalidRequest(
                    'default',
                    sprintf(
                        'The active SidecarTransportInterface binding (%s) does not implement %s.',
                        $transport::class,
                        SidecarPipelineInterface::class,
                    ),
                );
            }

            return $transport;
        });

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

            // Clear cloned concrete root transport singletons (and cloned lazy custom
            // SidecarTransportInterface singletons, never explicit ->instance() registrations) on
            // incoming Octane sandboxes so per-tenant config overrides never reuse root singletons.
            $prepareSandbox = function (mixed $event = null): void {
                $sandbox = (is_object($event) && isset($event->sandbox) && $event->sandbox instanceof Application && $event->sandbox !== $this->app)
                    ? $event->sandbox
                    : null;

                if ($sandbox === null || ! method_exists($sandbox, 'forgetInstance')) {
                    return;
                }

                foreach ([SidecarTransport::class, CircuitBreakerTransport::class] as $abstract) {
                    $sandboxInstance = ContainerInspector::sharedInstance($sandbox, $abstract);
                    if ($sandboxInstance === null) {
                        continue;
                    }

                    $rootInstance = ContainerInspector::sharedInstance($this->app, $abstract);
                    if ($sandboxInstance === $rootInstance) {
                        $sandbox->forgetInstance($abstract);
                    }
                }

                $sandboxIface = ContainerInspector::sharedInstance($sandbox, SidecarTransportInterface::class);
                if ($sandboxIface !== null
                    && $sandboxIface === ContainerInspector::sharedInstance($this->app, SidecarTransportInterface::class)
                    && ContainerInspector::bindingClosure($sandbox, SidecarTransportInterface::class) !== null) {
                    $sandbox->forgetInstance(SidecarTransportInterface::class);
                }
            };

            $flushResolved = function (mixed $event = null): void {
                $sandbox = (is_object($event) && isset($event->sandbox) && $event->sandbox instanceof Application && $event->sandbox !== $this->app)
                    ? $event->sandbox
                    : null;

                if ($sandbox !== null) {
                    $disconnectedManagers = [];
                    foreach ([$this->app, $sandbox] as $container) {
                        $manager = ContainerInspector::sharedInstance($container, SidecarManager::class);
                        if ($manager instanceof SidecarManager && ! in_array($manager, $disconnectedManagers, true)) {
                            $manager->disconnectSandbox($sandbox);
                            $disconnectedManagers[] = $manager;
                        }
                    }

                    $disconnectedTransports = [];
                    foreach (self::TRANSPORT_ABSTRACTS as $abstract) {
                        $sandboxInstance = ContainerInspector::sharedInstance($sandbox, $abstract);
                        if ($sandboxInstance === null) {
                            continue;
                        }

                        $rootInstance = ContainerInspector::sharedInstance($this->app, $abstract);
                        if ($sandboxInstance !== $rootInstance) {
                            if ($sandboxInstance instanceof SidecarTransportInterface && ! in_array($sandboxInstance, $disconnectedTransports, true)) {
                                $sandboxInstance->disconnect();
                                $disconnectedTransports[] = $sandboxInstance;
                            }

                            if (method_exists($sandbox, 'forgetInstance')) {
                                $sandbox->forgetInstance($abstract);
                            }
                        }
                    }
                }

                $flushedBridges = [];
                $containers = $sandbox !== null ? [$this->app, $sandbox] : [$this->app];
                foreach ($containers as $container) {
                    $bridge = ContainerInspector::sharedInstance($container, BridgeManager::class);
                    if ($bridge instanceof BridgeManager && ! in_array($bridge, $flushedBridges, true)) {
                        $bridge->flushResolvedModules($sandbox);
                        $flushedBridges[] = $bridge;
                    }
                }
            };

            // String-named Octane lifecycle hooks avoid a hard dependency on laravel/octane.
            $events->listen('Laravel\Octane\Events\RequestReceived', $prepareSandbox);
            $events->listen('Laravel\Octane\Events\TaskReceived', $prepareSandbox);
            $events->listen('Laravel\Octane\Events\TickReceived', $prepareSandbox);
            $events->listen('Laravel\Octane\Events\RequestTerminated', $flushResolved);
            $events->listen('Laravel\Octane\Events\TaskTerminated', $flushResolved);
            $events->listen('Laravel\Octane\Events\TickTerminated', $flushResolved);

            $events->listen('Laravel\Octane\Events\WorkerStopping', function (mixed $event = null) use ($flushResolved): void {
                $manager = ContainerInspector::sharedInstance($this->app, SidecarManager::class);
                if ($manager instanceof SidecarManager) {
                    $manager->disconnectAll();
                } else {
                    $disconnected = [];
                    foreach (self::TRANSPORT_ABSTRACTS as $abstract) {
                        $instance = ContainerInspector::sharedInstance($this->app, $abstract);
                        if ($instance instanceof SidecarTransportInterface && ! in_array($instance, $disconnected, true)) {
                            $instance->disconnect();
                            $disconnected[] = $instance;
                        }
                    }
                }

                $flushResolved($event);
            });
        }
    }

    private function buildSidecarTransport(Application $app): SidecarTransport
    {
        /** @var ConfigRepository $config */
        $config = $app->make('config');
        $rawToken = $config->get('rust_bridge.sidecar.auth_token');
        $authToken = is_string($rawToken) && trim($rawToken) !== '' ? trim($rawToken) : null;

        return new SidecarTransport(
            endpoint: (string) $config->get('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878'),
            connectTimeoutSeconds: (float) $config->get('rust_bridge.sidecar.connect_timeout_seconds', 2.0),
            readTimeoutSeconds: (float) $config->get('rust_bridge.sidecar.read_timeout_seconds', 30.0),
            persistent: (bool) $config->get('rust_bridge.sidecar.persistent', true),
            authToken: $authToken,
            maxResponseBytes: (int) $config->get('rust_bridge.sidecar.max_response_bytes', SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES),
            maxBatchCalls: (int) $config->get('rust_bridge.sidecar.max_batch_calls', SidecarTransport::DEFAULT_MAX_BATCH_CALLS),
            maxBatchResponseBytes: (int) $config->get('rust_bridge.sidecar.max_batch_response_bytes', SidecarTransport::DEFAULT_MAX_BATCH_RESPONSE_BYTES),
        );
    }

    private function sandboxMatchesRootDefaultConfig(Application $sandbox): bool
    {
        try {
            /** @var ConfigRepository $sandboxConfigRepo */
            $sandboxConfigRepo = $sandbox->make('config');
            /** @var ConfigRepository $rootConfigRepo */
            $rootConfigRepo = $this->app->make('config');

            $sandboxConfig = SidecarEndpointConfig::fromArray((array) $sandboxConfigRepo->get('rust_bridge.sidecar', []));
            $rootConfig = SidecarEndpointConfig::fromArray((array) $rootConfigRepo->get('rust_bridge.sidecar', []));

            return $sandboxConfig->equals($rootConfig);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function hasDistinctSandboxOverride(Application $sandbox, string $abstract): bool
    {
        return $this->hasDistinctSandboxSharedInstance($sandbox, $abstract)
            || ContainerInspector::hasDistinctBinding($sandbox, $this->app, $abstract);
    }

    private function hasDistinctSandboxSharedInstance(Application $sandbox, string $abstract): bool
    {
        $sandboxInstance = ContainerInspector::sharedInstance($sandbox, $abstract);
        if ($sandboxInstance === null) {
            return false;
        }

        return $sandboxInstance !== ContainerInspector::sharedInstance($this->app, $abstract);
    }
}
