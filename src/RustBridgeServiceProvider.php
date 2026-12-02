<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\Console\RustBridgeStatusCommand;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Sidecar\LaravelRustHttpClient;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Sidecar\TokioConcurrentTaskRunner;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Support\ImageInputValidator;

final class RustBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rust_bridge.php', 'rust_bridge');

        $this->app->singleton(ImageInputValidator::class, function (Application $app): ImageInputValidator {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new ImageInputValidator(
                maxInputBytes: (int) $config->get('rust_bridge.native.image_variants.limits.max_input_bytes', ImageInputValidator::DEFAULT_MAX_INPUT_BYTES),
                maxSourceWidth: (int) $config->get('rust_bridge.native.image_variants.limits.max_source_width', ImageVariantGenerator::MAX_DIMENSION),
                maxSourceHeight: (int) $config->get('rust_bridge.native.image_variants.limits.max_source_height', ImageVariantGenerator::MAX_DIMENSION),
                maxSourcePixels: (int) $config->get('rust_bridge.native.image_variants.limits.max_source_pixels', ImageInputValidator::DEFAULT_MAX_SOURCE_PIXELS),
                maxVariants: (int) $config->get('rust_bridge.native.image_variants.limits.max_variants', ImageInputValidator::DEFAULT_MAX_VARIANTS),
            );
        });

        $this->app->singleton(NativeExtensionDetector::class, function (Application $app): NativeExtensionDetector {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new NativeExtensionDetector(
                extensionName: (string) $config->get('rust_bridge.native.extension', 'laravel_rust_bridge'),
                expectedAbiVersion: (int) $config->get('rust_bridge.native.expected_abi_version', 1),
            );
        });

        $this->app->singleton(GdImageVariantGenerator::class, function (Application $app): GdImageVariantGenerator {
            return new GdImageVariantGenerator($app->make(ImageInputValidator::class));
        });

        $this->app->singleton(NativeImageVariantGenerator::class, function (Application $app): NativeImageVariantGenerator {
            return new NativeImageVariantGenerator(
                detector: $app->make(NativeExtensionDetector::class),
                validator: $app->make(ImageInputValidator::class),
            );
        });

        $this->app->singleton(NativeExtensionRegistry::class, function (Application $app): NativeExtensionRegistry {
            return new NativeExtensionRegistry($app);
        });

        $this->app->singleton(SidecarManager::class, function (Application $app): SidecarManager {
            return new SidecarManager($app);
        });

        $this->app->singleton(BridgeManager::class, function (Application $app): BridgeManager {
            /** @var ConfigRepository $config */
            $config = $app->make('config');
            $manager = new BridgeManager(
                app: $app,
                nativeExtensions: $app->make(NativeExtensionRegistry::class),
                sidecars: $app->make(SidecarManager::class),
            );

            // Register built-in reference modules through the exact same plugin API third-party packages use.
            $extensionSpec = NativeExtensionSpec::bundled(
                extensionName: (string) $config->get('rust_bridge.native.extension', 'laravel_rust_bridge'),
                expectedAbiVersion: (int) $config->get('rust_bridge.native.expected_abi_version', 1),
            );

            $manager->registerNativeModule(new NativeModuleDefinition(
                name: 'image-variants',
                extension: $extensionSpec,
                nativeFactory: static fn (Application $container): object => $container->make(NativeImageVariantGenerator::class),
                fallbackFactory: static fn (Application $container): object => $container->make(GdImageVariantGenerator::class),
                contract: null,
                mode: static fn (Application $container): BackendMode => BackendMode::fromConfig(
                    $container->make('config')->get('rust_bridge.native.backend', BackendMode::Auto->value),
                ),
                package: 'olgunozoktas/laravel-rust-bridge',
            ));

            $manager->registerSidecarModule(new SidecarModuleDefinition(
                name: 'laravel-http',
                factory: static fn (Application $container): object => $container->make(ConcurrentHttpClient::class),
                contract: null,
                sidecarConnection: 'default',
                package: 'olgunozoktas/laravel-rust-bridge',
            ));

            $manager->registerSidecarModule(new SidecarModuleDefinition(
                name: 'async-fanout',
                factory: static fn (Application $container): object => $container->make(ConcurrentTaskRunner::class),
                contract: null,
                sidecarConnection: 'default',
                package: 'olgunozoktas/laravel-rust-bridge',
            ));

            return $manager;
        });

        $this->app->bind(ImageVariantGenerator::class, function (Application $app): ImageVariantGenerator {
            return $app->make(BridgeManager::class)->images();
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

        $this->app->bind(SidecarTransportInterface::class, function (Application $app): SidecarTransportInterface {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            if ((bool) $config->get('rust_bridge.sidecar.circuit_breaker.enabled', false)) {
                return $app->make(CircuitBreakerTransport::class);
            }

            return $app->make(SidecarTransport::class);
        });

        $this->app->singleton(ConcurrentHttpClient::class, function (Application $app): ConcurrentHttpClient {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new LaravelRustHttpClient(
                transport: $app->make(SidecarTransportInterface::class),
                defaultMaxConcurrency: (int) $config->get('rust_bridge.sidecar.http.default_max_concurrency', 16),
            );
        });

        $this->app->singleton(ConcurrentTaskRunner::class, function (Application $app): ConcurrentTaskRunner {
            return new TokioConcurrentTaskRunner(
                transport: $app->make(SidecarTransportInterface::class),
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
    }
}
