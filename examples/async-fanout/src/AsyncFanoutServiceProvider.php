<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\AsyncFanout;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;

/**
 * Example standalone ServiceProvider showing how a separate Tokio concurrency sidecar
 * (`laravel-rust-async-fanout-sidecar`) plugs into the pure Laravel Rust Bridge core.
 */
final class AsyncFanoutServiceProvider extends ServiceProvider
{
    public const MODULE_NAME = 'async-fanout';

    public function boot(BridgeManager $bridge): void
    {
        $bridge->registerSidecarModule(new SidecarModuleDefinition(
            name: self::MODULE_NAME,
            factory: static fn (Application $app, SidecarTransportInterface $transport): object => new TokioConcurrentTaskRunner($transport),
            contract: ConcurrentTaskRunner::class,
            sidecarConnection: static function (Application $app): string {
                /** @var ConfigRepository $cfg */
                $cfg = $app->make('config');

                return (string) $cfg->get('rust_bridge.async_fanout.sidecar_connection', 'default');
            },
            package: 'examples/async-fanout',
        ));
    }
}
