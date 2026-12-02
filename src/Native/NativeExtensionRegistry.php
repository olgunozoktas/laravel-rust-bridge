<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Native;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Events\NativeFallbackTriggered;

/**
 * Flyweight registry caching NativeExtensionDetector instances per extension spec
 * and coordinating once-per-extension NativeFallbackTriggered domain events.
 */
final class NativeExtensionRegistry
{
    /** @var array<string, NativeExtensionDetector> */
    private array $detectors = [];

    /** @var array<string, bool> */
    private array $fallbackEventsDispatched = [];

    public function __construct(
        private readonly Application $app,
    ) {}

    /**
     * Returns a cached NativeExtensionDetector for any built-in or third-party extension spec.
     */
    public function detector(NativeExtensionSpec $spec): NativeExtensionDetector
    {
        if ($spec->extensionName === $this->bundledExtensionName() && $this->app->bound(NativeExtensionDetector::class)) {
            $bundled = $this->app->make(NativeExtensionDetector::class);
            if ($bundled->extensionName() === $spec->extensionName) {
                return $bundled;
            }
        }

        $cacheKey = $spec->extensionName.':'.$spec->expectedAbiVersion.':'.implode(',', $spec->allRequiredFunctions());

        return $this->detectors[$cacheKey] ??= NativeExtensionDetector::fromSpec($spec);
    }

    /**
     * Dispatches NativeFallbackTriggered at most once per extension name in the current process.
     */
    public function notifyFallbackOnce(NativeExtensionStatus $status): void
    {
        $key = $status->extension;

        if (isset($this->fallbackEventsDispatched[$key]) || ! $this->app->bound(Dispatcher::class)) {
            return;
        }

        $this->fallbackEventsDispatched[$key] = true;

        /** @var Dispatcher $events */
        $events = $this->app->make(Dispatcher::class);
        $events->dispatch(new NativeFallbackTriggered($status));
    }

    private function bundledExtensionName(): string
    {
        /** @var ConfigRepository $config */
        $config = $this->app->make('config');

        return (string) $config->get('rust_bridge.native.extension', 'laravel_rust_bridge');
    }
}
