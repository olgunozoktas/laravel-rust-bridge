<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Data\BridgeDiagnostics;

/**
 * @method static ImageVariantGenerator images(?string $driver = null)
 * @method static BridgeManager extendImageDriver(string $name, Closure $factory)
 * @method static ConcurrentHttpClient http()
 * @method static ConcurrentTaskRunner tasks()
 * @method static BridgeDiagnostics diagnostics(bool $probeSidecar = true)
 *
 * @see BridgeManager
 */
final class RustBridge extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BridgeManager::class;
    }
}
