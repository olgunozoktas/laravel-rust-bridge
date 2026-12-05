<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Native\NativeExtensionStatus;

it('keeps one detector for each spec and a new one when the ABI or the symbols change', function (): void {
    $registry = new NativeExtensionRegistry($this->app);
    $spec = NativeExtensionSpec::forExtension('acme_ext', 1, ['acme_run']);

    $detector = $registry->detector($spec);

    expect($registry->detector(NativeExtensionSpec::forExtension('acme_ext', 1, ['acme_run'])))->toBe($detector)
        ->and($registry->detector(NativeExtensionSpec::forExtension('acme_ext', 2, ['acme_run'])))->not->toBe($detector)
        ->and($registry->detector(NativeExtensionSpec::forExtension('acme_ext', 1, ['acme_stop'])))->not->toBe($detector);
});

it('returns an override detector for its extension name, for every spec of that name', function (): void {
    $registry = new NativeExtensionRegistry($this->app);
    $override = new NativeExtensionDetector('acme_ext', extensionLoadedProbe: fn (): bool => true);

    expect($registry->overrideDetector('acme_ext', $override))->toBe($registry)
        ->and($registry->detector(NativeExtensionSpec::forExtension('acme_ext', 1)))->toBe($override)
        ->and($registry->detector(NativeExtensionSpec::forExtension('acme_ext', 7)))->toBe($override)
        ->and($registry->detector(NativeExtensionSpec::forExtension('other_ext', 1)))->not->toBe($override);
});

it('dispatches NativeFallbackTriggered once for each extension name', function (): void {
    Event::fake([NativeFallbackTriggered::class]);
    $registry = new NativeExtensionRegistry($this->app);
    $status = fn (string $extension): NativeExtensionStatus => new NativeExtensionStatus(
        extension: $extension,
        loaded: false,
        compatible: false,
        version: null,
        abiVersion: null,
        expectedAbiVersion: 1,
        reason: 'extension_not_loaded',
    );

    $registry->notifyFallbackOnce($status('acme_ext'));
    $registry->notifyFallbackOnce($status('acme_ext'));
    $registry->notifyFallbackOnce($status('other_ext'));

    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 2);
    Event::assertDispatched(
        NativeFallbackTriggered::class,
        fn (NativeFallbackTriggered $event): bool => $event->status->extension === 'acme_ext' && $event->fallbackBackend === 'php-gd',
    );
    Event::assertDispatched(
        NativeFallbackTriggered::class,
        fn (NativeFallbackTriggered $event): bool => $event->status->extension === 'other_ext',
    );
});
