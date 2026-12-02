<?php

declare(strict_types=1);

namespace Olgun\RustBridge;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Sidecar\LaravelRustHttpClient;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Sidecar\TokioConcurrentTaskRunner;

final class RustBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rust_bridge.php', 'rust_bridge');

        $this->app->singleton(NativeExtensionDetector::class, function (Application $app): NativeExtensionDetector {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new NativeExtensionDetector(
                extensionName: (string) $config->get('rust_bridge.native.extension', 'laravel_rust_bridge'),
                expectedAbiVersion: (int) $config->get('rust_bridge.native.expected_abi_version', 1),
            );
        });

        $this->app->singleton(GdImageVariantGenerator::class);

        $this->app->singleton(NativeImageVariantGenerator::class, function (Application $app): NativeImageVariantGenerator {
            return new NativeImageVariantGenerator($app->make(NativeExtensionDetector::class));
        });

        $this->app->bind(ImageVariantGenerator::class, function (Application $app): ImageVariantGenerator {
            /** @var ConfigRepository $config */
            $config = $app->make('config');
            $mode = BackendMode::fromConfig($config->get('rust_bridge.native.backend', BackendMode::Auto->value));
            $detector = $app->make(NativeExtensionDetector::class);

            return match ($mode) {
                BackendMode::Php => $app->make(GdImageVariantGenerator::class),
                BackendMode::Native => (function () use ($app, $detector): ImageVariantGenerator {
                    $detector->assertCompatible();

                    return $app->make(NativeImageVariantGenerator::class);
                })(),
                BackendMode::Auto => $detector->inspect()->compatible
                    ? $app->make(NativeImageVariantGenerator::class)
                    : $app->make(GdImageVariantGenerator::class),
            };
        });

        $this->app->singleton(SidecarTransport::class, function (Application $app): SidecarTransport {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new SidecarTransport(
                endpoint: (string) $config->get('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878'),
                connectTimeoutSeconds: (float) $config->get('rust_bridge.sidecar.connect_timeout_seconds', 2.0),
                readTimeoutSeconds: (float) $config->get('rust_bridge.sidecar.read_timeout_seconds', 30.0),
                persistent: (bool) $config->get('rust_bridge.sidecar.persistent', true),
            );
        });

        $this->app->singleton(ConcurrentHttpClient::class, function (Application $app): ConcurrentHttpClient {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new LaravelRustHttpClient(
                transport: $app->make(SidecarTransport::class),
                defaultMaxConcurrency: (int) $config->get('rust_bridge.sidecar.http.default_max_concurrency', 16),
            );
        });

        $this->app->singleton(ConcurrentTaskRunner::class, function (Application $app): ConcurrentTaskRunner {
            return new TokioConcurrentTaskRunner(
                transport: $app->make(SidecarTransport::class),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/rust_bridge.php' => $this->app->configPath('rust_bridge.php'),
            ], 'rust-bridge-config');
        }
    }
}
