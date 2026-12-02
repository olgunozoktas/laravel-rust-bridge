<?php

declare(strict_types=1);

use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Php\GdImageVariantGenerator;

it('falls back to the pure PHP GD implementation in auto mode when extension is missing', function (): void {
    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionName: 'laravel_rust_bridge',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => false,
    ));

    config()->set('rust_bridge.native.backend', 'auto');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(GdImageVariantGenerator::class)
        ->and($generator->backendName())->toBe('php-gd');
});

it('falls back to PHP GD in auto mode when native extension ABI version is incompatible', function (): void {
    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionName: 'laravel_rust_bridge',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (): bool => true,
        abiVersionProbe: fn (): int => 99,
        versionProbe: fn (): string => '9.9.0',
    ));

    config()->set('rust_bridge.native.backend', 'auto');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(GdImageVariantGenerator::class)
        ->and($generator->backendName())->toBe('php-gd');
});

it('selects native backend in auto mode when extension is loaded and ABI matches', function (): void {
    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionName: 'laravel_rust_bridge',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (): bool => true,
        abiVersionProbe: fn (): int => 1,
        versionProbe: fn (): string => '0.1.0',
    ));

    config()->set('rust_bridge.native.backend', 'auto');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(NativeImageVariantGenerator::class)
        ->and($generator->backendName())->toBe('native');
});

it('throws a clear installation error in native mode when extension is missing', function (): void {
    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionName: 'laravel_rust_bridge',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => false,
    ));

    config()->set('rust_bridge.native.backend', 'native');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'is not loaded in PHP');
});

it('throws a clear version mismatch error in native mode when ABI version differs', function (): void {
    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionName: 'laravel_rust_bridge',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (): bool => true,
        abiVersionProbe: fn (): int => 2,
        versionProbe: fn (): string => '0.2.0',
    ));

    config()->set('rust_bridge.native.backend', 'native');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'reports ABI version 2, but this package requires ABI version 1');
});

it('throws a clear error when backend mode config is invalid', function (): void {
    config()->set('rust_bridge.native.backend', 'unsupported-mode');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'Expected one of: auto, native, php');
});

it('always uses PHP GD when backend mode is explicitly set to php', function (): void {
    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionName: 'laravel_rust_bridge',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (): bool => true,
        abiVersionProbe: fn (): int => 1,
        versionProbe: fn (): string => '0.1.0',
    ));

    config()->set('rust_bridge.native.backend', 'php');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(GdImageVariantGenerator::class);
});
