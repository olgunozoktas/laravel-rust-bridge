<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Throwable;

/**
 * Factory and Flyweight manager for named Rust sidecar connections.
 *
 * Resolves the default sidecar transport or any named third-party sidecar daemon configured
 * via register() or `config/rust_bridge.php` (`sidecars.<name>`), transparently applying
 * CircuitBreakerTransport decoration when enabled.
 */
final class SidecarManager
{
    /** @var array<string, SidecarEndpointConfig> */
    private array $configs = [];

    /** @var array<string, SidecarTransportInterface> */
    private array $transports = [];

    public function __construct(
        private readonly Application $app,
    ) {}

    public function register(string $name, SidecarEndpointConfig $config): self
    {
        $trimmed = trim($name);
        if ($trimmed === '' || $trimmed === 'default') {
            throw new InvalidArgumentException('Named sidecar connection cannot be empty or "default".');
        }

        if (isset($this->transports[$name])) {
            $this->transports[$name]->disconnect();
            unset($this->transports[$name]);
        }

        $this->configs[$name] = $config;

        return $this;
    }

    /**
     * Disconnects every cached named sidecar socket (and optionally resolved shared default transports)
     * while preserving circuit breaker state across reconnects and never instantiating non-shared bindings.
     */
    public function disconnectAll(bool $includeDefault = true): void
    {
        foreach ($this->transports as $transport) {
            $transport->disconnect();
        }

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
            if (! $this->app->resolved($abstract)) {
                continue;
            }
            if (! method_exists($this->app, 'isShared') || ! $this->app->isShared($abstract)) {
                continue;
            }

            $instance = $this->app->make($abstract);
            if ($instance instanceof SidecarTransportInterface && ! in_array($instance, $disconnected, true)) {
                $instance->disconnect();
                $disconnected[] = $instance;
            }
        }
    }

    /**
     * Resolves a persistent (and optionally circuit-broken) transport for "default" or any named sidecar.
     *
     * When `$app` is supplied (for example an Octane request sandbox container), `"default"` resolves
     * `SidecarTransportInterface` from `$app` rather than the root container, preserving sandbox isolation.
     */
    public function connection(string $name = 'default', ?Application $app = null): SidecarTransportInterface
    {
        $container = $app ?? $this->app;

        if ($name === 'default') {
            return $container->make(SidecarTransportInterface::class);
        }

        if (isset($this->transports[$name])) {
            return $this->transports[$name];
        }

        $config = $this->resolveConfig($name, $container);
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

        $wrapped = $config->circuitBreakerEnabled
            ? new CircuitBreakerTransport(
                inner: $transport,
                failureThreshold: $config->circuitBreakerFailureThreshold,
                cooldownSeconds: $config->circuitBreakerCooldownSeconds,
            )
            : $transport;

        return $this->transports[$name] = $wrapped;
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
                    $health = $this->connection($name)->call('system', 'health', [], idempotent: true);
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

    private function resolveConfig(string $name, ?Application $app = null): SidecarEndpointConfig
    {
        if (isset($this->configs[$name])) {
            return $this->configs[$name];
        }

        $container = $app ?? $this->app;
        /** @var ConfigRepository $config */
        $config = $container->make('config');
        $configured = $config->get('rust_bridge.sidecars', []);
        $raw = is_array($configured) ? ($configured[$name] ?? null) : null;

        if (is_array($raw)) {
            return $this->configs[$name] = SidecarEndpointConfig::fromArray($raw);
        }

        throw new InvalidArgumentException(sprintf(
            'Sidecar connection "%s" is not registered. Register it via RustBridge::registerSidecar() or config/rust_bridge.php under `sidecars.%s`.',
            $name,
            $name,
        ));
    }

    /**
     * @return array<string, SidecarEndpointConfig>
     */
    private function allNamedConfigs(): array
    {
        $all = $this->configs;

        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $configured = $config->get('rust_bridge.sidecars', []);

        if (is_array($configured)) {
            foreach ($configured as $name => $raw) {
                if (is_string($name) && trim($name) !== '' && trim($name) !== 'default' && is_array($raw) && ! isset($all[$name])) {
                    $all[$name] = SidecarEndpointConfig::fromArray($raw);
                }
            }
        }

        ksort($all);

        return $all;
    }
}
