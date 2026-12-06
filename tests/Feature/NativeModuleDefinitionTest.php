<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;

/**
 * Builds a BridgeContext whose detector for "acme_ext" reports the given state.
 */
function nativeModuleContext(Application $app, bool $loaded, int $abi = 1, ?string $version = '1.0.0'): BridgeContext
{
    $registry = new NativeExtensionRegistry($app);
    $registry->overrideDetector('acme_ext', new NativeExtensionDetector(
        extensionName: 'acme_ext',
        expectedAbiVersion: 1,
        extensionLoadedProbe: fn (): bool => $loaded,
        abiVersionProbe: fn (): int => $abi,
        versionProbe: $version !== null ? fn (): string => $version : null,
    ));

    return new BridgeContext($registry, new SidecarManager($app));
}

function nativeModule(BackendMode|string|Closure $mode, bool $withFallback = true): NativeModuleDefinition
{
    return new NativeModuleDefinition(
        name: 'acme',
        extension: NativeExtensionSpec::forExtension('acme_ext', 1),
        nativeFactory: fn (): object => (object) ['backend' => 'native'],
        fallbackFactory: $withFallback ? fn (): object => (object) ['backend' => 'php'] : null,
        mode: $mode,
        package: 'acme/pkg',
    );
}

it('refuses an empty native module name and an unknown mode string', function (): void {
    expect(fn () => new NativeModuleDefinition(
        name: ' ',
        extension: NativeExtensionSpec::forExtension('acme_ext'),
        nativeFactory: fn (): object => new stdClass,
    ))->toThrow(InvalidArgumentException::class, 'Native module name cannot be empty.')
        ->and(fn () => nativeModule('fast'))->toThrow(NativeExtensionException::class, 'Invalid rust_bridge.native.backend value "fast"');
});

it('resolves the backend mode from an enum, a string or a closure', function (): void {
    expect(nativeModule(BackendMode::Php)->resolveBackendMode($this->app))->toBe(BackendMode::Php)
        ->and(nativeModule(' Native ')->resolveBackendMode($this->app))->toBe(BackendMode::Native)
        ->and(nativeModule(fn (): string => 'php')->resolveBackendMode($this->app))->toBe(BackendMode::Php)
        ->and(nativeModule(fn (): BackendMode => BackendMode::Auto)->resolveBackendMode($this->app))->toBe(BackendMode::Auto);

    $definition = nativeModule(fn (): string => 'nope');
    expect(fn () => $definition->resolveBackendMode($this->app))->toThrow(NativeExtensionException::class);

    expect($definition->name())->toBe('acme')
        ->and($definition->transport())->toBe('native')
        ->and($definition->package())->toBe('acme/pkg')
        ->and($definition->contract())->toBeNull();
});

it('refuses php mode when the module has no PHP fallback', function (): void {
    $context = nativeModuleContext($this->app, loaded: true);

    try {
        nativeModule(BackendMode::Php, withFallback: false)->resolve($this->app, $context);
        $this->fail('expected NativeExtensionException');
    } catch (NativeExtensionException $exception) {
        expect($exception->context())->toMatchArray(['reason' => 'no_php_fallback', 'module' => 'acme', 'extension' => 'acme_ext']);
    }
});

it('throws the detector error in auto mode when the extension is missing and there is no fallback', function (): void {
    Event::fake([NativeFallbackTriggered::class]);
    $context = nativeModuleContext($this->app, loaded: false);

    try {
        nativeModule(BackendMode::Auto, withFallback: false)->resolve($this->app, $context);
        $this->fail('expected NativeExtensionException');
    } catch (NativeExtensionException $exception) {
        expect($exception->context()['reason'])->toBe('extension_not_loaded');
    }

    Event::assertNotDispatched(NativeFallbackTriggered::class);
});

it('picks the native or the PHP backend for each mode and extension state', function (string $mode, bool $loaded, int $abi, string $expected): void {
    Event::fake([NativeFallbackTriggered::class]);

    $resolved = nativeModule($mode)->resolve($this->app, nativeModuleContext($this->app, $loaded, $abi));

    expect($resolved->backend)->toBe($expected);
})->with([
    'auto, compatible' => ['auto', true, 1, 'native'],
    'auto, missing' => ['auto', false, 1, 'php'],
    'auto, ABI mismatch' => ['auto', true, 2, 'php'],
    'php, compatible' => ['php', true, 1, 'php'],
    'native, compatible' => ['native', true, 1, 'native'],
]);

it('reports the active backend and the extension detail in diagnose()', function (
    string $mode,
    bool $withFallback,
    bool $loaded,
    int $abi,
    string $status,
    string $detail,
): void {
    $diagnostic = nativeModule($mode, $withFallback)->diagnose($this->app, nativeModuleContext($this->app, $loaded, $abi));

    expect($diagnostic->status)->toBe($status)
        ->and($diagnostic->detail)->toBe($detail)
        ->and($diagnostic->transport)->toBe('native')
        ->and($diagnostic->package)->toBe('acme/pkg');
})->with([
    'php with fallback' => ['php', true, true, 1, 'php fallback', 'ext:acme_ext v1.0.0 (ABI 1/1)'],
    'php without fallback' => ['php', false, true, 1, 'unavailable (no fallback)', 'ext:acme_ext v1.0.0 (ABI 1/1)'],
    'native, compatible' => ['native', true, true, 1, 'native', 'ext:acme_ext v1.0.0 (ABI 1/1)'],
    'native, ABI mismatch' => ['native', true, true, 3, 'unavailable (native required)', 'ext:acme_ext v1.0.0 (ABI 3/1)'],
    'auto, missing, fallback' => ['auto', true, false, 1, 'php fallback', 'ext:acme_ext not loaded (mode:auto)'],
    'auto, missing, no fallback' => ['auto', false, false, 1, 'unavailable', 'ext:acme_ext not loaded (mode:auto)'],
]);

it('shows an unknown version in diagnose() when the extension has no version function', function (): void {
    $context = nativeModuleContext($this->app, loaded: true, version: null);

    expect(nativeModule('auto')->diagnose($this->app, $context)->detail)->toBe('ext:acme_ext vunknown (ABI 1/1)');
});
