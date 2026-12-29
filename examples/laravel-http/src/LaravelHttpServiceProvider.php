<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;

/**
 * Example standalone ServiceProvider showing how a separate Tokio sidecar extension
 * (`laravel-rust-http-sidecar` powered by first-party `laravel-rust =0.1.4`) plugs into
 * the pure Laravel Rust Bridge core.
 */
final class LaravelHttpServiceProvider extends ServiceProvider
{
    public const MODULE_NAME = 'laravel-http';

    public function boot(BridgeManager $bridge): void
    {
        $bridge->registerSidecarModule(new SidecarModuleDefinition(
            name: self::MODULE_NAME,
            factory: static function (Application $app, SidecarTransportInterface $transport): object {
                /** @var ConfigRepository $cfg */
                $cfg = $app->make('config');

                return new LaravelRustHttpClient(
                    transport: $transport,
                    defaultMaxConcurrency: (int) $cfg->get('rust_bridge.laravel_http.default_max_concurrency', 16),
                );
            },
            contract: ConcurrentHttpClient::class,
            sidecarConnection: static function (Application $app): string {
                /** @var ConfigRepository $cfg */
                $cfg = $app->make('config');

                return (string) $cfg->get('rust_bridge.laravel_http.sidecar_connection', 'default');
            },
            package: 'examples/laravel-http',
        ));
    }
}
