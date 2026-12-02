<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Native\NativeExtensionDetector;

it('falls back to the pure PHP GD implementation in auto mode when extension is missing', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => false,
        ),
    );

    config()->set('rust_bridge.native.backend', 'auto');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(GdImageVariantGenerator::class)
        ->and($generator->backendName())->toBe('php-gd');
});

it('falls back to PHP GD in auto mode when native extension ABI version is incompatible', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => true,
            functionExistsProbe: fn (): bool => true,
            abiVersionProbe: fn (): int => 99,
            versionProbe: fn (): string => '9.9.0',
        ),
    );

    config()->set('rust_bridge.native.backend', 'auto');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(GdImageVariantGenerator::class)
        ->and($generator->backendName())->toBe('php-gd');
});

it('selects native backend in auto mode when extension is loaded and ABI matches', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => true,
            functionExistsProbe: fn (): bool => true,
            abiVersionProbe: fn (): int => 1,
            versionProbe: fn (): string => '0.2.0',
        ),
    );

    config()->set('rust_bridge.native.backend', 'auto');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(NativeImageVariantGenerator::class)
        ->and($generator->backendName())->toBe('native');
});

it('throws a clear installation error in native mode when extension is missing', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => false,
        ),
    );

    config()->set('rust_bridge.native.backend', 'native');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'is not loaded in PHP');
});

it('throws a clear version mismatch error in native mode when ABI version differs', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => true,
            functionExistsProbe: fn (): bool => true,
            abiVersionProbe: fn (): int => 2,
            versionProbe: fn (): string => '0.2.0',
        ),
    );

    config()->set('rust_bridge.native.backend', 'native');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'reports ABI version 2, but this module requires ABI version 1');
});

it('throws a clear error when backend mode config is invalid', function (): void {
    config()->set('rust_bridge.native.backend', 'unsupported-mode');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'Expected one of: auto, native, php');
});

it('always uses PHP GD when backend mode is explicitly set to php', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => true,
            functionExistsProbe: fn (): bool => true,
            abiVersionProbe: fn (): int => 1,
            versionProbe: fn (): string => '0.2.0',
        ),
    );

    config()->set('rust_bridge.native.backend', 'php');

    $generator = $this->app->make(ImageVariantGenerator::class);

    expect($generator)->toBeInstanceOf(GdImageVariantGenerator::class);
});
