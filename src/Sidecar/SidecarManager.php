<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Support\ContainerInspector;
use Throwable;
use WeakMap;

/**
 * Factory and Flyweight manager for named Rust sidecar connections.
 *
 * Resolves the default sidecar transport or any named third-party sidecar daemon configured
 * via register() or `config/rust_bridge.php` (`sidecars.<name>`), transparently applying
 * CircuitBreakerTransport decoration when enabled.
 *
 * Per-request Octane sandbox containers (`$app !== $this->app`) are strictly isolated in a
 * WeakMap so tenant overrides never read or poison root `$this->configs` or `$this->transports`.
 */
final class SidecarManager
{
    /** @var array<string, SidecarEndpointConfig> Programmatically registered root configs via register(). */
    private array $registeredConfigs = [];

    /** @var array<string, SidecarEndpointConfig> Root container config cache resolved from config/rust_bridge.php. */
    private array $configs = [];

    /** @var array<string, SidecarTransportInterface> Root container persistent transports. */
    private array $transports = [];

    /** @var WeakMap<Application, array<string, SidecarTransportInterface>> Isolated Octane sandbox transports. */
    private WeakMap $sandboxTransports;

    /** @var WeakMap<Application, list<SidecarTransportInterface>> Additional sandbox-scoped transports (e.g. extended default transports) to disconnect on RequestTerminated. */
    private WeakMap $trackedSandboxTransports;

    /** @var WeakMap<Application, bool> Re-entry guard preventing infinite recursion when resolving default SidecarTransportInterface bindings/extenders. */
    private WeakMap $resolvingDefaultInterface;

    /** @var WeakMap<Application, SidecarTransportInterface> Memoized per-sandbox default base transport when extenders are active. */
    private WeakMap $sandboxBaseTransports;

    /** @var WeakMap<Application, bool> True when a sandbox's default base transport delegates directly to root's live transport (must NOT be disconnected on RequestTerminated). */
    private WeakMap $sandboxBaseUsesRoot;

    /** @var WeakMap<Application, SidecarTransportInterface> Per-sandbox cached decorated default transport backed by root's live base (dropped without disconnect on RequestTerminated). */
    private WeakMap $sandboxRootBackedWrappers;

    /** @var WeakMap<Application, bool> Single-resolution flag set while resolving a root-backed default SidecarTransportInterface so unrelated sandbox transports are still tracked. */
    private WeakMap $pendingRootBackedDefault;

    public function __construct(
        private readonly Application $app,
        private readonly ?\Closure $defaultInterfaceBinding = null,
    ) {
        $this->sandboxTransports = new WeakMap();
        $this->trackedSandboxTransports = new WeakMap();
        $this->resolvingDefaultInterface = new WeakMap();
        $this->sandboxBaseTransports = new WeakMap();
        $this->sandboxBaseUsesRoot = new WeakMap();
        $this->sandboxRootBackedWrappers = new WeakMap();
        $this->pendingRootBackedDefault = new WeakMap();
    }

    /**
     * Returns `true` when `$sandbox`'s resolved default base transport is backed by root's shared
     * live transport (so `RequestTerminated` must NOT call `disconnect()` on wrappers delegating to it).
     *
     * @internal
     */
    public function sandboxUsesRootDefaultBase(Application $sandbox): bool
    {
        return $this->sandboxBaseUsesRoot[$sandbox] ?? false;
    }

    /**
     * Consumes the one-shot root-backed resolution marker for the active `SidecarTransportInterface`
     * resolution on `$sandbox`, ensuring unrelated sandbox transports resolved later in the same
     * request are still tracked for `RequestTerminated` disconnect.
     *
     * @internal
     */
    public function consumePendingRootBackedResolution(Application $sandbox): bool
    {
        if (! ($this->pendingRootBackedDefault[$sandbox] ?? false)) {
            return false;
        }

        unset($this->pendingRootBackedDefault[$sandbox]);

        return true;
    }

    public function register(string $name, SidecarEndpointConfig $config): self
    {
        $name = trim($name);
        if ($name === '' || $name === 'default') {
            throw new InvalidArgumentException('Named sidecar connection cannot be empty or "default".');
        }

        if (isset($this->transports[$name])) {
            $this->transports[$name]->disconnect();
            unset($this->transports[$name]);
        }

        unset($this->configs[$name]);
        $this->registeredConfigs[$name] = $config;

        return $this;
    }

    /**
     * Tracks a sandbox-scoped transport so `disconnectSandbox()` closes its socket on `RequestTerminated`
     * without affecting root persistent transports.
     *
     * @internal
     */
    public function trackSandboxTransport(Application $sandbox, SidecarTransportInterface $transport): void
    {
        if ($sandbox === $this->app) {
            return;
        }

        foreach ([
            SidecarTransport::class,
            CircuitBreakerTransport::class,
            SidecarTransportInterface::class,
            SidecarPipelineInterface::class,
        ] as $abstract) {
            if (ContainerInspector::sharedInstance($sandbox, $abstract) === $transport) {
                return;
            }
        }

        $tracked = $this->trackedSandboxTransports[$sandbox] ?? [];
        if (! in_array($transport, $tracked, true)) {
            $tracked[] = $transport;
            $this->trackedSandboxTransports[$sandbox] = $tracked;
        }
    }

    /**
     * Disconnects and drops all named and tracked sidecar transports created for a specific Octane sandbox container.
     */
    public function disconnectSandbox(Application $sandbox): void
    {
        $disconnected = [];

        if (isset($this->sandboxTransports[$sandbox])) {
            foreach ($this->sandboxTransports[$sandbox] as $transport) {
                if (! in_array($transport, $disconnected, true)) {
                    $transport->disconnect();
                    $disconnected[] = $transport;
                }
            }

            unset($this->sandboxTransports[$sandbox]);
        }

        if (isset($this->trackedSandboxTransports[$sandbox])) {
            // Disconnect outermost/most-recently-resolved transports first (e.g. decorator before base).
            foreach (array_reverse($this->trackedSandboxTransports[$sandbox]) as $transport) {
                if (! in_array($transport, $disconnected, true)) {
                    $transport->disconnect();
                    $disconnected[] = $transport;
                }
            }

            unset($this->trackedSandboxTransports[$sandbox]);
        }

        unset(
            $this->resolvingDefaultInterface[$sandbox],
            $this->sandboxBaseTransports[$sandbox],
            $this->sandboxBaseUsesRoot[$sandbox],
            $this->sandboxRootBackedWrappers[$sandbox],
            $this->pendingRootBackedDefault[$sandbox],
        );
    }

    /**
     * Disconnects and drops all named and tracked sidecar transports across every Octane sandbox container,
     * leaving root persistent transports untouched.
     */
    public function disconnectAllSandboxes(): void
    {
        $sandboxes = [];
        foreach ([
            $this->sandboxTransports,
            $this->trackedSandboxTransports,
            $this->sandboxBaseTransports,
            $this->sandboxBaseUsesRoot,
            $this->sandboxRootBackedWrappers,
            $this->pendingRootBackedDefault,
        ] as $map) {
            foreach ($map as $sandbox => $_value) {
                if (! in_array($sandbox, $sandboxes, true)) {
                    $sandboxes[] = $sandbox;
                }
            }
        }

        foreach ($sandboxes as $sandbox) {
            $this->disconnectSandbox($sandbox);
        }
    }

    /**
     * Disconnects every cached named sidecar socket (root and sandbox, plus optionally resolved shared
     * default transports) while preserving circuit breaker state across reconnects and never instantiating
     * non-shared bindings.
     */
    public function disconnectAll(bool $includeDefault = true): void
    {
        foreach ($this->transports as $transport) {
            $transport->disconnect();
        }

        $this->disconnectAllSandboxes();

        if (! $includeDefault) {
            return;
        }

        $disconnected = [];
        foreach ([
            SidecarTransport::class,
            CircuitBreakerTransport::class,
            SidecarTransportInterface::class,
            SidecarPipelineInterface::class,
        ] as $abstract) {
            $instance = ContainerInspector::sharedInstance($this->app, $abstract);
            if ($instance instanceof SidecarTransportInterface && ! in_array($instance, $disconnected, true)) {
                $instance->disconnect();
                $disconnected[] = $instance;
            }
        }
    }

    /**
     * Resolves a persistent (and optionally circuit-broken) transport for "default" or any named sidecar.
     *
     * When `$app` is a separate Octane sandbox container (`$app !== $this->app`), `$name` is first
     * resolved against `$app` (preserving fail-closed rejection if removed from sandbox config).
     * When the resolved sandbox config matches root's config (`SidecarEndpointConfig::equals()`),
     * the call delegates to root so single-tenant Octane workers reuse persistent sockets and shared
     * `CircuitBreakerTransport` state across requests. Any tenant override stays strictly isolated in
     * `$this->sandboxTransports[$app]` and is disconnected on `RequestTerminated`.
     */
    public function connection(string $name = 'default', ?Application $app = null): SidecarTransportInterface
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Named sidecar connection cannot be empty.');
        }

        $container = $this->resolveActiveApplication($app);

        if ($container !== $this->app) {
            if ($name === 'default' && ($this->resolvingDefaultInterface[$container] ?? false)) {
                return $this->resolveSandboxDefaultBaseTransport($container);
            }

            if ($name === 'default') {
                $sandboxOverride = $this->resolveDistinctSandboxSharedTransport($container, SidecarTransportInterface::class);
                if ($sandboxOverride !== null) {
                    return $sandboxOverride;
                }
            }

            if ($name === 'default' && isset($this->sandboxRootBackedWrappers[$container])) {
                if ($this->canReuseSandboxRootDefault($container)) {
                    return $this->sandboxRootBackedWrappers[$container];
                }

                unset(
                    $this->sandboxRootBackedWrappers[$container],
                    $this->sandboxBaseTransports[$container],
                    $this->sandboxBaseUsesRoot[$container],
                    $this->pendingRootBackedDefault[$container],
                );
            }

            $sandboxMap = $this->sandboxTransports[$container] ?? [];
            if (isset($sandboxMap[$name])) {
                return $sandboxMap[$name];
            }

            if ($name === 'default'
                && (ContainerInspector::hasDistinctBindingDefinition($container, $this->app, SidecarTransportInterface::class)
                    || $this->hasCustomInterfaceBinding($container)
                    || ContainerInspector::hasAnyExtenders($container, SidecarTransportInterface::class))) {
                $this->resolvingDefaultInterface[$container] = true;
                try {
                    $resolved = $container->make(SidecarTransportInterface::class);
                } finally {
                    unset(
                        $this->resolvingDefaultInterface[$container],
                        $this->pendingRootBackedDefault[$container],
                    );
                }

                if ($resolved instanceof SidecarTransportInterface) {
                    if ($this->sandboxUsesRootDefaultBase($container)) {
                        $this->sandboxRootBackedWrappers[$container] = $resolved;
                    } elseif (ContainerInspector::sharedInstance($container, SidecarTransportInterface::class) !== $resolved) {
                        $sandboxMap[$name] = $resolved;
                        $this->sandboxTransports[$container] = $sandboxMap;
                    }

                    return $resolved;
                }
            }

            $sandboxConfig = $this->resolveConfig($name, $container);
            if ($name === 'default') {
                $concreteAbstract = $sandboxConfig->circuitBreakerEnabled
                    ? CircuitBreakerTransport::class
                    : SidecarTransport::class;
                $concreteOverride = $this->resolveDistinctSandboxTransport($container, $concreteAbstract);
                if ($concreteOverride !== null) {
                    if (ContainerInspector::sharedInstance($container, $concreteAbstract) !== $concreteOverride) {
                        $sandboxMap[$name] = $concreteOverride;
                        $this->sandboxTransports[$container] = $sandboxMap;
                    }

                    return $concreteOverride;
                }

                // Decorator: when circuit_breaker.enabled = true and a sandbox overrides SidecarTransport::class
                // directly (via instance(), singleton(), bind(), or extend()) without overriding
                // CircuitBreakerTransport::class, wrap that sandbox inner transport in a sandbox-scoped
                // CircuitBreakerTransport instead of delegating back to root.
                if ($sandboxConfig->circuitBreakerEnabled) {
                    $innerOverride = $this->resolveDistinctSandboxTransport($container, SidecarTransport::class);
                    if ($innerOverride !== null) {
                        $wrapped = new CircuitBreakerTransport(
                            inner: $innerOverride,
                            failureThreshold: $sandboxConfig->circuitBreakerFailureThreshold,
                            cooldownSeconds: $sandboxConfig->circuitBreakerCooldownSeconds,
                        );
                        $sandboxMap[$name] = $wrapped;
                        $this->sandboxTransports[$container] = $sandboxMap;

                        return $wrapped;
                    }
                }
            }

            $rootConfig = $this->tryResolveRootConfig($name);
            if ($rootConfig !== null && $sandboxConfig->equals($rootConfig)) {
                return $this->connection($name, $this->app);
            }

            if ($name === 'default') {
                $concreteAbstract = $sandboxConfig->circuitBreakerEnabled
                    ? CircuitBreakerTransport::class
                    : SidecarTransport::class;
                if (ContainerInspector::hasAnyExtenders($container, $concreteAbstract)
                    || ($sandboxConfig->circuitBreakerEnabled && ContainerInspector::hasAnyExtenders($container, SidecarTransport::class))) {
                    $resolved = $container->make($concreteAbstract);
                    if ($resolved instanceof SidecarTransportInterface) {
                        if (ContainerInspector::sharedInstance($container, $concreteAbstract) !== $resolved) {
                            $sandboxMap[$name] = $resolved;
                            $this->sandboxTransports[$container] = $sandboxMap;
                        }

                        return $resolved;
                    }
                }
            }

            $wrapped = $this->buildTransport($sandboxConfig);
            $sandboxMap[$name] = $wrapped;
            $this->sandboxTransports[$container] = $sandboxMap;

            return $wrapped;
        }

        if ($name === 'default') {
            return $container->make(SidecarTransportInterface::class);
        }

        if (isset($this->transports[$name])) {
            return $this->transports[$name];
        }

        $config = $this->resolveConfig($name, $this->app);

        return $this->transports[$name] = $this->buildTransport($config);
    }

    /**
     * Builds or resolves the undecorated base transport for `SidecarTransportInterface::class` on an
     * Octane sandbox without re-invoking `SidecarTransportInterface::class`, memoized per sandbox so
     * repeated resolutions reuse the same base socket.
     *
     * When ONLY root registered extenders (no sandbox-distinct extenders or concrete overrides) AND
     * sandbox config matches root's config, returns root's undecorated concrete base and marks
     * `$sandboxBaseUsesRoot[$sandbox] = true` so root's extenders wrap it exactly once and
     * `RequestTerminated` never disconnects root's live socket. When a sandbox adds its own distinct
     * extenders or overrides tenant config (including mid-request tenant middleware), builds a
     * sandbox-isolated base transport tracked for clean teardown on `RequestTerminated`.
     *
     * @internal
     */
    public function resolveSandboxDefaultBaseTransport(Application $sandbox): SidecarTransportInterface
    {
        if (isset($this->sandboxBaseTransports[$sandbox])) {
            if (! ($this->sandboxBaseUsesRoot[$sandbox] ?? false)) {
                unset($this->pendingRootBackedDefault[$sandbox]);

                return $this->sandboxBaseTransports[$sandbox];
            }

            if ($this->canReuseSandboxRootDefault($sandbox)) {
                $this->pendingRootBackedDefault[$sandbox] = true;

                return $this->sandboxBaseTransports[$sandbox];
            }

            unset(
                $this->sandboxRootBackedWrappers[$sandbox],
                $this->sandboxBaseTransports[$sandbox],
                $this->sandboxBaseUsesRoot[$sandbox],
                $this->pendingRootBackedDefault[$sandbox],
            );
        }

        $sandboxConfig = $this->resolveConfig('default', $sandbox);
        $concreteAbstract = $sandboxConfig->circuitBreakerEnabled
            ? CircuitBreakerTransport::class
            : SidecarTransport::class;

        $concreteOverride = $this->resolveDistinctSandboxTransport($sandbox, $concreteAbstract);
        if ($concreteOverride !== null) {
            $this->sandboxBaseUsesRoot[$sandbox] = false;
            unset($this->pendingRootBackedDefault[$sandbox]);
            $this->sandboxBaseTransports[$sandbox] = $concreteOverride;
            $this->trackSandboxTransport($sandbox, $concreteOverride);

            return $concreteOverride;
        }

        if ($sandboxConfig->circuitBreakerEnabled) {
            $innerOverride = $this->resolveDistinctSandboxTransport($sandbox, SidecarTransport::class);
            if ($innerOverride !== null) {
                $wrapped = new CircuitBreakerTransport(
                    inner: $innerOverride,
                    failureThreshold: $sandboxConfig->circuitBreakerFailureThreshold,
                    cooldownSeconds: $sandboxConfig->circuitBreakerCooldownSeconds,
                );
                $this->sandboxBaseUsesRoot[$sandbox] = false;
                unset($this->pendingRootBackedDefault[$sandbox]);
                $this->sandboxBaseTransports[$sandbox] = $wrapped;
                $this->trackSandboxTransport($sandbox, $wrapped);

                return $wrapped;
            }
        }

        if (! ContainerInspector::hasDistinctBinding($sandbox, $this->app, SidecarTransportInterface::class)) {
            $rootConfig = $this->tryResolveRootConfig('default');
            if ($rootConfig !== null && $sandboxConfig->equals($rootConfig)) {
                /** @var SidecarTransportInterface $rootBase */
                $rootBase = $this->app->make($concreteAbstract);
                $this->sandboxBaseUsesRoot[$sandbox] = true;
                $this->pendingRootBackedDefault[$sandbox] = true;
                $this->sandboxBaseTransports[$sandbox] = $rootBase;

                return $rootBase;
            }
        }

        $transport = $this->buildTransport($sandboxConfig);
        $this->sandboxBaseUsesRoot[$sandbox] = false;
        unset($this->pendingRootBackedDefault[$sandbox]);
        $this->sandboxBaseTransports[$sandbox] = $transport;
        $this->trackSandboxTransport($sandbox, $transport);

        return $transport;
    }

    /**
     * Returns `true` only when `$sandbox` still matches root's default sidecar config and has no
     * sandbox-distinct binding, extender, or concrete transport override that invalidates a cached
     * root-backed default transport (e.g., after tenant middleware mutates sandbox config).
     */
    private function canReuseSandboxRootDefault(Application $sandbox): bool
    {
        if (ContainerInspector::hasDistinctBinding($sandbox, $this->app, SidecarTransportInterface::class)) {
            return false;
        }

        $sandboxConfig = $this->resolveConfig('default', $sandbox);
        $concreteAbstract = $sandboxConfig->circuitBreakerEnabled
            ? CircuitBreakerTransport::class
            : SidecarTransport::class;

        if ($this->hasDistinctSandboxTransportDefinition($sandbox, $concreteAbstract)
            || ($sandboxConfig->circuitBreakerEnabled && $this->hasDistinctSandboxTransportDefinition($sandbox, SidecarTransport::class))) {
            return false;
        }

        $rootConfig = $this->tryResolveRootConfig('default');

        return $rootConfig !== null && $sandboxConfig->equals($rootConfig);
    }

    private function hasDistinctSandboxTransportDefinition(Application $sandbox, string $abstract): bool
    {
        $sandboxInstance = ContainerInspector::sharedInstance($sandbox, $abstract);
        $rootInstance = ContainerInspector::sharedInstance($this->app, $abstract);
        if ($sandboxInstance instanceof SidecarTransportInterface && $sandboxInstance !== $rootInstance) {
            return true;
        }

        return ContainerInspector::hasDistinctBinding($sandbox, $this->app, $abstract);
    }

    /**
     * Probes every registered named sidecar connection (excluding "default") and returns health metadata.
     *
     * @return array<string, array{endpoint: string, auth_configured: bool, circuit_breaker_enabled: bool, health: array<string, mixed>|null, error: string|null}>
     */
    public function probeNamedConnections(bool $probeLive): array
    {
        $results = [];

        foreach ($this->allNamedConfigs() as $name => $endpointConfig) {
            $health = null;
            $error = null;

            if ($probeLive) {
                try {
                    $health = $this->connection($name, $this->app)->call('system', 'health', [], idempotent: true);
                } catch (Throwable $exception) {
                    $error = $exception->getMessage();
                }
            }

            $results[$name] = [
                'endpoint' => $endpointConfig->endpoint,
                'auth_configured' => $endpointConfig->hasAuthToken(),
                'circuit_breaker_enabled' => $endpointConfig->circuitBreakerEnabled,
                'health' => $health,
                'error' => $error,
            ];
        }

        return $results;
    }

    private function resolveActiveApplication(?Application $app): Application
    {
        if ($app !== null) {
            return $app;
        }

        $active = Container::getInstance();

        return $active instanceof Application ? $active : $this->app;
    }

    private function hasCustomInterfaceBinding(Application $container): bool
    {
        if ($this->defaultInterfaceBinding === null) {
            return false;
        }

        $current = ContainerInspector::bindingClosure($container, SidecarTransportInterface::class);

        return $current !== null && $current !== $this->defaultInterfaceBinding;
    }

    private function resolveDistinctSandboxSharedTransport(Application $sandbox, string $abstract): ?SidecarTransportInterface
    {
        $sandboxInstance = ContainerInspector::sharedInstance($sandbox, $abstract);
        if (! $sandboxInstance instanceof SidecarTransportInterface) {
            return null;
        }

        $rootInstance = ContainerInspector::sharedInstance($this->app, $abstract);

        return $sandboxInstance !== $rootInstance ? $sandboxInstance : null;
    }

    private function resolveDistinctSandboxTransport(Application $sandbox, string $abstract): ?SidecarTransportInterface
    {
        $shared = $this->resolveDistinctSandboxSharedTransport($sandbox, $abstract);
        if ($shared !== null) {
            return $shared;
        }

        if (! ContainerInspector::hasDistinctBinding($sandbox, $this->app, $abstract)) {
            return null;
        }

        $resolved = $sandbox->make($abstract);

        return $resolved instanceof SidecarTransportInterface ? $resolved : null;
    }

    private function buildTransport(SidecarEndpointConfig $config): SidecarPipelineInterface
    {
        $transport = new SidecarTransport(
            endpoint: $config->endpoint,
            connectTimeoutSeconds: $config->connectTimeoutSeconds,
            readTimeoutSeconds: $config->readTimeoutSeconds,
            persistent: $config->persistent,
            authToken: $config->authToken,
            maxResponseBytes: $config->maxResponseBytes,
            maxBatchCalls: $config->maxBatchCalls,
            maxBatchResponseBytes: $config->maxBatchResponseBytes,
        );

        return $config->circuitBreakerEnabled
            ? new CircuitBreakerTransport(
                inner: $transport,
                failureThreshold: $config->circuitBreakerFailureThreshold,
                cooldownSeconds: $config->circuitBreakerCooldownSeconds,
            )
            : $transport;
    }

    private function resolveConfig(string $name, ?Application $app = null): SidecarEndpointConfig
    {
        $name = trim($name);
        $container = $app ?? $this->app;

        if ($container !== $this->app) {
            // Sandbox containers NEVER read or write root `$this->configs[$name]`.
            // Unmodified sandboxes inherit boot-time register(); revoking via null or setting a non-array fails closed.
            /** @var ConfigRepository $config */
            $config = $container->make('config');

            if ($name === 'default') {
                return SidecarEndpointConfig::fromArray((array) $config->get('rust_bridge.sidecar', []));
            }

            $configured = $config->get('rust_bridge.sidecars', []);
            $lookup = $this->findConfiguredSidecar($configured, $name);

            if (isset($this->registeredConfigs[$name])) {
                /** @var ConfigRepository $rootConfig */
                $rootConfig = $this->app->make('config');
                $rootConfigured = $rootConfig->get('rust_bridge.sidecars', []);

                // If tenant explicitly wiped `rust_bridge.sidecars` (e.g. null / scalar while root has an array),
                // or explicitly set `rust_bridge.sidecars.<name> => null` (found=true, value=null vs root found=false),
                // fail closed instead of leaking root's boot-time `registerSidecar()` config.
                if (is_array($configured) || ! is_array($rootConfigured)) {
                    $rootLookup = $this->findConfiguredSidecar($rootConfigured, $name);
                    if ($lookup === $rootLookup) {
                        return $this->registeredConfigs[$name];
                    }
                }
            }

            if ($lookup['found'] && is_array($lookup['value'])) {
                return SidecarEndpointConfig::fromArray($lookup['value']);
            }

            throw new InvalidArgumentException(sprintf(
                'Sidecar connection "%s" is not registered. Register it via RustBridge::registerSidecar() or config/rust_bridge.php under `sidecars.%s`.',
                $name,
                $name,
            ));
        }

        if (isset($this->registeredConfigs[$name])) {
            return $this->registeredConfigs[$name];
        }

        if (isset($this->configs[$name])) {
            return $this->configs[$name];
        }

        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $configured = $config->get('rust_bridge.sidecars', []);
        $lookup = $this->findConfiguredSidecar($configured, $name);

        if ($lookup['found'] && is_array($lookup['value'])) {
            return $this->configs[$name] = SidecarEndpointConfig::fromArray($lookup['value']);
        }

        throw new InvalidArgumentException(sprintf(
            'Sidecar connection "%s" is not registered. Register it via RustBridge::registerSidecar() or config/rust_bridge.php under `sidecars.%s`.',
            $name,
            $name,
        ));
    }

    /**
     * Looks up a named sidecar entry from `rust_bridge.sidecars` with exact-key precedence and
     * trimmed-key fallback, distinguishing an absent key (`found: false`) from an explicit
     * revocation (`found: true, value: null`).
     *
     * @return array{found: bool, value: mixed}
     */
    private function findConfiguredSidecar(mixed $configured, string $name): array
    {
        if (! is_array($configured)) {
            return ['found' => false, 'value' => null];
        }

        if (array_key_exists($name, $configured)) {
            return ['found' => true, 'value' => $configured[$name]];
        }

        foreach ($configured as $key => $value) {
            if (is_string($key) && trim($key) === $name) {
                return ['found' => true, 'value' => $value];
            }
        }

        return ['found' => false, 'value' => null];
    }

    /**
     * Resolves root's configured endpoint for `$name` without mutating root `$this->configs` or throwing.
     */
    private function tryResolveRootConfig(string $name): ?SidecarEndpointConfig
    {
        try {
            if ($name === 'default') {
                /** @var ConfigRepository $config */
                $config = $this->app->make('config');

                return SidecarEndpointConfig::fromArray((array) $config->get('rust_bridge.sidecar', []));
            }

            if (isset($this->registeredConfigs[$name])) {
                return $this->registeredConfigs[$name];
            }

            if (isset($this->configs[$name])) {
                return $this->configs[$name];
            }

            /** @var ConfigRepository $config */
            $config = $this->app->make('config');
            $configured = $config->get('rust_bridge.sidecars', []);
            $lookup = $this->findConfiguredSidecar($configured, $name);

            return ($lookup['found'] && is_array($lookup['value']))
                ? SidecarEndpointConfig::fromArray($lookup['value'])
                : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array<string, SidecarEndpointConfig>
     */
    private function allNamedConfigs(): array
    {
        $all = $this->registeredConfigs + $this->configs;

        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $configured = $config->get('rust_bridge.sidecars', []);

        if (is_array($configured)) {
            // Exact non-padded keys take precedence over whitespace-padded keys (matching findConfiguredSidecar()).
            foreach ($configured as $name => $raw) {
                if (! is_string($name)) {
                    continue;
                }
                $trimmed = trim($name);
                if ($trimmed === $name && $trimmed !== '' && $trimmed !== 'default' && is_array($raw) && ! isset($all[$trimmed])) {
                    $all[$trimmed] = SidecarEndpointConfig::fromArray($raw);
                }
            }

            foreach ($configured as $name => $raw) {
                if (! is_string($name)) {
                    continue;
                }
                $trimmed = trim($name);
                if ($trimmed !== '' && $trimmed !== 'default' && is_array($raw) && ! isset($all[$trimmed])) {
                    $all[$trimmed] = SidecarEndpointConfig::fromArray($raw);
                }
            }
        }

        ksort($all);

        return $all;
    }
}
