<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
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
use Olgun\RustBridge\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Support\ImageInputValidator;
use Throwable;

/**
 * Central Laravel Manager coordinating built-in and third-party Rust modules.
 *
 * Follows the Open/Closed Principle via polymorphic RustModuleDefinition plugins,
 * delegating native extension caching/events to NativeExtensionRegistry and named
 * sidecar transport lifecycles to SidecarManager.
 */
final class BridgeManager
{
    /** @var array<string, Closure(Application): ImageVariantGenerator> */
    private array $customImageDrivers = [];

    /** @var array<string, RustModuleDefinition> */
    private array $modules = [];

    private readonly NativeExtensionRegistry $nativeExtensions;

    private readonly SidecarManager $sidecars;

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

        $contract = $definition->contract();
        if ($contract !== null) {
            $this->app->bind($contract, function (Application $app) use ($name): object {
                return $app->make(self::class)->module($name);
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
     * Registers a named third-party sidecar endpoint speaking NDJSON RPC Protocol v1.
     */
    public function registerSidecar(string $name, SidecarEndpointConfig $config): self
    {
        $this->sidecars->register($name, $config);

        return $this;
    }

    /**
     * Resolves any registered built-in or third-party Rust module by name.
     */
    public function module(string $name): object
    {
        if (! isset($this->modules[$name])) {
            throw new InvalidArgumentException(sprintf('Rust bridge module "%s" is not registered.', $name));
        }

        return $this->modules[$name]->resolve($this->app, $this->runtimeContext());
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
     * Returns a cached NativeExtensionDetector for any built-in or third-party extension spec.
     */
    public function detector(NativeExtensionSpec $spec): NativeExtensionDetector
    {
        return $this->nativeExtensions->detector($spec);
    }

    /**
     * Resolves the default sidecar transport or any named third-party sidecar transport.
     */
    public function sidecar(string $name = 'default'): SidecarTransportInterface
    {
        return $this->sidecars->connection($name);
    }

    /**
     * Resolves an ImageVariantGenerator by explicit driver name ("auto", "native", "php", or a
     * custom driver registered via `extendImageDriver()`), defaulting to config.
     */
    public function images(?string $driver = null): ImageVariantGenerator
    {
        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $selected = $driver ?? (string) $config->get('rust_bridge.native.backend', BackendMode::Auto->value);

        if (isset($this->customImageDrivers[$selected])) {
            return ($this->customImageDrivers[$selected])($this->app);
        }

        $mode = BackendMode::fromConfig($selected);
        $detector = $this->app->make(NativeExtensionDetector::class);

        return match ($mode) {
            BackendMode::Php => $this->app->make(GdImageVariantGenerator::class),
            BackendMode::Native => (function () use ($detector): ImageVariantGenerator {
                $detector->assertCompatible();

                return $this->app->make(NativeImageVariantGenerator::class);
            })(),
            BackendMode::Auto => (function () use ($detector): ImageVariantGenerator {
                $status = $detector->inspect();
                if ($status->compatible) {
                    return $this->app->make(NativeImageVariantGenerator::class);
                }

                $this->nativeExtensions->notifyFallbackOnce($status);

                return $this->app->make(GdImageVariantGenerator::class);
            })(),
        };
    }

    /**
     * Registers a custom ImageVariantGenerator driver (Laravel Manager extension pattern).
     *
     * @param  Closure(Application): ImageVariantGenerator  $factory
     */
    public function extendImageDriver(string $name, Closure $factory): self
    {
        $this->customImageDrivers[$name] = $factory;

        return $this;
    }

    public function http(): ConcurrentHttpClient
    {
        return $this->app->make(ConcurrentHttpClient::class);
    }

    public function tasks(): ConcurrentTaskRunner
    {
        return $this->app->make(ConcurrentTaskRunner::class);
    }

    public function diagnostics(bool $probeSidecar = true): BridgeDiagnostics
    {
        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $mode = BackendMode::fromConfig($config->get('rust_bridge.native.backend', BackendMode::Auto->value));
        $nativeStatus = $this->app->make(NativeExtensionDetector::class)->inspect();

        $activeBackend = match ($mode) {
            BackendMode::Php => 'php-gd',
            BackendMode::Native => $nativeStatus->compatible ? 'native' : 'unavailable (native required)',
            BackendMode::Auto => $nativeStatus->compatible ? 'native' : 'php-gd',
        };

        $sidecarHealth = null;
        $sidecarError = null;
        if ($probeSidecar) {
            try {
                $sidecarHealth = $this->http()->health();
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

        $validator = $this->app->make(ImageInputValidator::class);
        $token = $config->get('rust_bridge.sidecar.auth_token');

        return new BridgeDiagnostics(
            configuredMode: $mode,
            activeImageBackend: $activeBackend,
            nativeStatus: $nativeStatus,
            sidecarEndpoint: (string) $config->get('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878'),
            sidecarAuthConfigured: is_string($token) && trim($token) !== '',
            circuitBreakerEnabled: (bool) $config->get('rust_bridge.sidecar.circuit_breaker.enabled', false),
            sidecarHealth: $sidecarHealth,
            sidecarError: $sidecarError,
            imageLimits: [
                'max_input_bytes' => $validator->maxInputBytes,
                'max_source_width' => $validator->maxSourceWidth,
                'max_source_height' => $validator->maxSourceHeight,
                'max_source_pixels' => $validator->maxSourcePixels,
                'max_variants' => $validator->maxVariants,
            ],
            modules: $moduleDiagnostics,
            sidecars: $namedSidecars,
        );
    }

    private function runtimeContext(): BridgeContext
    {
        return new BridgeContext(
            nativeExtensions: $this->nativeExtensions,
            sidecars: $this->sidecars,
        );
    }
}
