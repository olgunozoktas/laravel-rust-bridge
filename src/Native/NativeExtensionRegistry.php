<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Native;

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

    /** @var array<string, NativeExtensionDetector> */
    private array $overrides = [];

    /** @var array<string, bool> */
    private array $fallbackEventsDispatched = [];

    public function __construct(
        private readonly Application $app,
    ) {}

    /**
     * Registers a custom detector override for an extension name (useful for testing or custom probes).
     */
    public function overrideDetector(string $extensionName, NativeExtensionDetector $detector): self
    {
        $this->overrides[$extensionName] = $detector;

        return $this;
    }

    /**
     * Returns a cached NativeExtensionDetector for any compiled native Rust extension spec.
     */
    public function detector(NativeExtensionSpec $spec): NativeExtensionDetector
    {
        if (isset($this->overrides[$spec->extensionName])) {
            return $this->overrides[$spec->extensionName];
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
}
