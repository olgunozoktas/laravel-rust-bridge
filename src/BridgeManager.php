<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Data\BridgeDiagnostics;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Support\ImageInputValidator;
use Throwable;

/**
 * Central Laravel Manager coordinating native extension drivers, sidecar clients, custom driver
 * extensions, fallback events, and runtime health diagnostics.
 */
final class BridgeManager
{
    /** @var array<string, Closure(Application): ImageVariantGenerator> */
    private array $customImageDrivers = [];

    private bool $fallbackEventDispatched = false;

    public function __construct(
        private readonly Application $app,
    ) {}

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
            BackendMode::Native => $this->resolveNativeStrict($detector),
            BackendMode::Auto => $this->resolveAuto($detector),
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
        $detector = $this->app->make(NativeExtensionDetector::class);
        $nativeStatus = $detector->inspect();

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
        );
    }

    private function resolveNativeStrict(NativeExtensionDetector $detector): ImageVariantGenerator
    {
        $detector->assertCompatible();

        return $this->app->make(NativeImageVariantGenerator::class);
    }

    private function resolveAuto(NativeExtensionDetector $detector): ImageVariantGenerator
    {
        $status = $detector->inspect();
        if ($status->compatible) {
            return $this->app->make(NativeImageVariantGenerator::class);
        }

        if (! $this->fallbackEventDispatched && $this->app->bound(Dispatcher::class)) {
            $this->fallbackEventDispatched = true;
            /** @var Dispatcher $events */
            $events = $this->app->make(Dispatcher::class);
            $events->dispatch(new NativeFallbackTriggered($status));
        }

        return $this->app->make(GdImageVariantGenerator::class);
    }
}
