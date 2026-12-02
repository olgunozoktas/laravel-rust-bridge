<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\BridgeDiagnostics;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;

/**
 * @method static BridgeManager registerModule(RustModuleDefinition $definition)
 * @method static BridgeManager registerNativeModule(NativeModuleDefinition $definition)
 * @method static BridgeManager registerSidecar(string $name, SidecarEndpointConfig $config)
 * @method static BridgeManager registerSidecarModule(SidecarModuleDefinition $definition)
 * @method static object module(string $name)
 * @method static bool hasModule(string $name)
 * @method static list<string> registeredModules()
 * @method static NativeExtensionDetector detector(NativeExtensionSpec $spec)
 * @method static SidecarTransportInterface sidecar(string $name = 'default')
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
