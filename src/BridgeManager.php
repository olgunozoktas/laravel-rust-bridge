<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\BridgeDiagnostics;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Throwable;

/**
 * Pure Laravel Manager coordinating third-party and application Rust modules across
 * in-process native extensions (`ext-php-rs`) and out-of-process Tokio sidecar daemons.
 *
 * Follows the Open/Closed Principle via polymorphic RustModuleDefinition plugins,
 * delegating native extension caching/events to NativeExtensionRegistry and named
 * sidecar lifecycles to SidecarManager.
 */
final class BridgeManager
{
    /** @var array<string, RustModuleDefinition> */
    private array $modules = [];

    /** @var array<string, object> */
    private array $resolvedModules = [];

    private readonly NativeExtensionRegistry $nativeExtensions;

    private readonly SidecarManager $sidecars;

    /** One immutable context for every module() call: it holds only the two shared registries. */
    private ?BridgeContext $runtimeContext = null;

    public function __construct(
        private readonly Application $app,
        ?NativeExtensionRegistry $nativeExtensions = null,
        ?SidecarManager $sidecars = null,
    ) {
        $this->nativeExtensions = $nativeExtensions ?? new NativeExtensionRegistry($app);
        $this->sidecars = $sidecars ?? new SidecarManager($app);
    }

    /**
     * Registers any polymorphic RustModuleDefinition (native, sidecar, or custom transport).
     *
     * When `$definition->contract()` is non-null, binds that interface in Laravel's service
     * container so application code can inject it directly.
     */
    public function registerModule(RustModuleDefinition $definition): self
    {
        $name = $definition->name();
        $this->modules[$name] = $definition;
        unset($this->resolvedModules[$name]);

        $contract = $definition->contract();
        if ($contract !== null) {
            $this->app->bind($contract, function (Application $app) use ($name): object {
                return $app->make(self::class)->module($name, $app);
            });
        }

        return $this;
    }

    /**
     * Convenience helper for registering an in-process native (`ext-php-rs`) module.
     */
    public function registerNativeModule(NativeModuleDefinition $definition): self
    {
        return $this->registerModule($definition);
    }

    /**
     * Convenience helper for registering an out-of-process Tokio sidecar module.
     */
    public function registerSidecarModule(SidecarModuleDefinition $definition): self
    {
        return $this->registerModule($definition);
    }

    /**
     * Registers a named sidecar endpoint speaking NDJSON RPC Protocol v1.
     */
    public function registerSidecar(string $name, SidecarEndpointConfig $config): self
    {
        $this->sidecars->register($name, $config);
        $this->resolvedModules = [];

        return $this;
    }

    /**
     * Overrides the NativeExtensionDetector for a given extension name (useful for testing or custom probes).
     */
    public function overrideDetector(string $extensionName, NativeExtensionDetector $detector): self
    {
        $this->nativeExtensions->overrideDetector($extensionName, $detector);
        $this->resolvedModules = [];

        return $this;
    }

    /**
     * Resolves any registered Rust module by name (memoized per BridgeManager lifecycle on the root container;
     * sandbox containers resolve directly against the active sandbox without leaking request state into root cache).
     */
    public function module(string $name, ?Application $app = null): object
    {
        if (! isset($this->modules[$name])) {
            throw new InvalidArgumentException(sprintf('Rust bridge module "%s" is not registered.', $name));
        }

        $container = $this->resolveActiveApplication($app);
        if ($container !== $this->app) {
            return $this->modules[$name]->resolve($container, $this->runtimeContext());
        }

        return $this->resolvedModules[$name] ??= $this->modules[$name]->resolve($this->app, $this->runtimeContext());
    }

    public function hasModule(string $name): bool
    {
        return isset($this->modules[$name]);
    }

    /**
     * Returns every registered module name sorted alphabetically.
     *
     * @return list<string>
     */
    public function registeredModules(): array
    {
        $names = array_keys($this->modules);
        sort($names);

        return $names;
    }

    /**
     * Returns a cached NativeExtensionDetector for any compiled native Rust extension spec.
     */
    public function detector(NativeExtensionSpec $spec): NativeExtensionDetector
    {
        return $this->nativeExtensions->detector($spec);
    }

    /**
     * Clears memoized module instances (e.g. between Laravel Octane requests) and disconnects
     * isolated sandbox sidecar transports without dropping root persistent connections.
     */
    public function flushResolvedModules(?Application $sandbox = null): void
    {
        $this->resolvedModules = [];

        if ($sandbox !== null) {
            $this->sidecars->disconnectSandbox($sandbox);
        } else {
            $this->sidecars->disconnectAllSandboxes();
        }
    }

    /**
     * Disconnects all cached persistent sidecar sockets (e.g. on Octane WorkerStopping).
     */
    public function disconnectSidecars(bool $includeDefault = true): void
    {
        $this->sidecars->disconnectAll($includeDefault);
    }

    /**
     * Resolves the default sidecar transport or any named sidecar transport.
     */
    public function sidecar(string $name = 'default', ?Application $app = null): SidecarTransportInterface
    {
        return $this->sidecars->connection($name, $this->resolveActiveApplication($app));
    }

    /**
     * Returns runtime diagnostics for the default sidecar, all named sidecars, and every registered module.
     */
    public function diagnostics(bool $probeSidecar = true): BridgeDiagnostics
    {
        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $mode = BackendMode::fromConfig($config->get('rust_bridge.native.backend', BackendMode::Auto->value));

        $sidecarHealth = null;
        $sidecarError = null;
        if ($probeSidecar) {
            try {
                $sidecarHealth = $this->sidecar('default', $this->app)->call('system', 'health', [], idempotent: true);
            } catch (Throwable $exception) {
                $sidecarError = $exception->getMessage();
            }
        }

        $namedSidecars = $this->sidecars->probeNamedConnections($probeSidecar);
        $context = new BridgeContext(
            nativeExtensions: $this->nativeExtensions,
            sidecars: $this->sidecars,
            probeSidecars: $probeSidecar,
            defaultSidecarHealth: $sidecarHealth,
            namedSidecars: $namedSidecars,
        );

        $moduleDiagnostics = [];
        foreach ($this->modules as $definition) {
            $moduleDiagnostics[] = $definition->diagnose($this->app, $context);
        }

        $token = $config->get('rust_bridge.sidecar.auth_token');

        return new BridgeDiagnostics(
            configuredMode: $mode,
            sidecarEndpoint: (string) $config->get('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878'),
            sidecarAuthConfigured: is_string($token) && trim($token) !== '',
            circuitBreakerEnabled: (bool) $config->get('rust_bridge.sidecar.circuit_breaker.enabled', false),
            sidecarHealth: $sidecarHealth,
            sidecarError: $sidecarError,
            modules: $moduleDiagnostics,
            sidecars: $namedSidecars,
        );
    }

    private function resolveActiveApplication(?Application $app): Application
    {
        if ($app !== null) {
            return $app;
        }

        $active = Container::getInstance();

        return $active instanceof Application ? $active : $this->app;
    }

    private function runtimeContext(): BridgeContext
    {
        return $this->runtimeContext ??= new BridgeContext(
            nativeExtensions: $this->nativeExtensions,
            sidecars: $this->sidecars,
        );
    }
}
