<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

it('inspects arbitrary third-party native extensions via NativeExtensionSpec', function (): void {
    $spec = NativeExtensionSpec::forExtension(
        extensionName: 'acme_markdown',
        expectedAbiVersion: 2,
        requiredFunctions: ['acme_markdown_to_html'],
    );

    $compatible = NativeExtensionDetector::fromSpec(
        spec: $spec,
        extensionLoadedProbe: fn (string $ext): bool => $ext === 'acme_markdown',
        functionExistsProbe: fn (string $fn): bool => in_array($fn, [
            'acme_markdown_to_html',
            'acme_markdown_version',
            'acme_markdown_abi_version',
        ], true),
        abiVersionProbe: fn (): int => 2,
        versionProbe: fn (): string => '1.4.0',
    );

    $status = $compatible->inspect();
    expect($status->loaded)->toBeTrue()
        ->and($status->compatible)->toBeTrue()
        ->and($status->extension)->toBe('acme_markdown')
        ->and($status->version)->toBe('1.4.0')
        ->and($status->abiVersion)->toBe(2);

    $missingSymbol = NativeExtensionDetector::fromSpec(
        spec: $spec,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (string $fn): bool => $fn !== 'acme_markdown_to_html',
    );
    expect($missingSymbol->inspect()->reason)->toBe('missing_symbol:acme_markdown_to_html')
        ->and(fn () => $missingSymbol->assertCompatible())
        ->toThrow(NativeExtensionException::class, 'acme_markdown_to_html');

    $abiMismatch = NativeExtensionDetector::fromSpec(
        spec: $spec,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (): bool => true,
        abiVersionProbe: fn (): int => 1,
        versionProbe: fn (): string => '1.0.0',
    );
    expect($abiMismatch->inspect()->reason)->toBe('abi_mismatch')
        ->and(fn () => $abiMismatch->assertCompatible())
        ->toThrow(NativeExtensionException::class, 'ABI version 1');

    // Extension without ABI or version functions still verifies extension_loaded + required symbols.
    $simpleSpec = new NativeExtensionSpec(
        extensionName: 'acme_simple',
        expectedAbiVersion: 0,
        requiredFunctions: ['acme_simple_run'],
        versionFunction: null,
        abiVersionFunction: null,
    );
    $simple = NativeExtensionDetector::fromSpec(
        spec: $simpleSpec,
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (string $fn): bool => $fn === 'acme_simple_run',
    );
    expect($simple->inspect()->compatible)->toBeTrue()
        ->and($simple->inspect()->abiVersion)->toBeNull();
});

it('registers a third-party native module with container binding, fallback event, and dynamic mode', function (): void {
    Event::fake([NativeFallbackTriggered::class]);

    $contract = 'AcmeFakeMarkdownContract';

    config()->set('acme_markdown.backend', 'auto');

    RustBridge::registerNativeModule(new NativeModuleDefinition(
        name: 'acme-markdown',
        extension: NativeExtensionSpec::forExtension(
            extensionName: 'acme_markdown_uninstalled',
            expectedAbiVersion: 1,
            requiredFunctions: ['acme_markdown_to_html'],
        ),
        nativeFactory: fn (Application $app, NativeExtensionDetector $detector): object => (object) ['engine' => 'rust'],
        fallbackFactory: fn (Application $app): object => (object) ['engine' => 'php-fallback'],
        contract: $contract,
        mode: fn (Application $app): string => (string) $app->make('config')->get('acme_markdown.backend', 'auto'),
        package: 'acme/laravel-rust-markdown',
    ));

    expect(RustBridge::hasModule('acme-markdown'))->toBeTrue()
        ->and(RustBridge::registeredModules())->toContain('acme-markdown');

    // Container resolution uses PHP fallback in auto mode and emits NativeFallbackTriggered once.
    $resolved = $this->app->make($contract);
    expect($resolved->engine)->toBe('php-fallback');
    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 1);

    // Second resolution does not re-dispatch the fallback event.
    $this->app->make($contract);
    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 1);

    // Dynamic closure mode reacts immediately when config changes to strict native mode and cache is flushed.
    config()->set('acme_markdown.backend', 'native');
    RustBridge::flushResolvedModules();
    expect(fn () => $this->app->make($contract))
        ->toThrow(NativeExtensionException::class, 'acme_markdown_uninstalled');

    // A module with no PHP fallback fails clearly in php mode.
    RustBridge::registerNativeModule(new NativeModuleDefinition(
        name: 'acme-no-fallback',
        extension: NativeExtensionSpec::forExtension('acme_only_rust', 1),
        nativeFactory: fn (): object => (object) ['engine' => 'rust'],
        fallbackFactory: null,
        mode: BackendMode::Php,
    ));

    expect(fn () => RustBridge::module('acme-no-fallback'))
        ->toThrow(NativeExtensionException::class, 'no pure PHP fallback');
});

it('manages named third-party sidecars with secret redaction, config discovery, and circuit breaking', function (): void {
    $endpointConfig = new SidecarEndpointConfig(
        endpoint: 'tcp://127.0.0.1:7899',
        authToken: 'secret-third-party-token',
        circuitBreakerEnabled: true,
        circuitBreakerFailureThreshold: 3,
        circuitBreakerCooldownSeconds: 5.0,
    );

    expect($endpointConfig->__debugInfo()['authToken'])->toBe('[REDACTED]')
        ->and(json_encode($endpointConfig->__debugInfo()))->not->toContain('secret-third-party-token');

    expect(fn () => RustBridge::registerSidecar('default', $endpointConfig))
        ->toThrow(InvalidArgumentException::class, 'cannot be empty or "default"')
        ->and(fn () => RustBridge::sidecar('unregistered-sidecar'))
        ->toThrow(InvalidArgumentException::class, 'not registered');

    // Named sidecar configured via config/rust_bridge.php is discovered automatically.
    config()->set('rust_bridge.sidecars.acme-search', [
        'endpoint' => 'tcp://127.0.0.1:7891',
        'auth_token' => 'cfg-token',
        'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 2, 'cooldown_seconds' => 3.0],
    ]);

    $transport = RustBridge::sidecar('acme-search');
    expect($transport)->toBeInstanceOf(CircuitBreakerTransport::class)
        ->and(RustBridge::sidecar('acme-search'))->toBe($transport);
});

it('connects a third-party sidecar module to a dedicated named sidecar end-to-end and reports diagnostics', function (): void {
    $root = dirname(__DIR__, 2);
    $sidecarBinary = $root.'/target/release/laravel-rust-async-fanout-sidecar';

    if (! is_file($sidecarBinary)) {
        $this->markTestSkipped('Build laravel-rust-async-fanout-sidecar first.');
    }

    $token = 'third-party-token-'.bin2hex(random_bytes(8));
    $sidecar = ProcessHelper::startAndWaitReady([
        '/usr/bin/env',
        'ACME_SIDECAR_TOKEN='.$token,
        $sidecarBinary,
        '--listen',
        'tcp://127.0.0.1:0',
        '--auth-token-env',
        'ACME_SIDECAR_TOKEN',
    ]);

    try {
        RustBridge::registerSidecar('acme-worker', new SidecarEndpointConfig(
            endpoint: $sidecar->readyEndpoint,
            authToken: $token,
            circuitBreakerEnabled: true,
        ));

        $contract = 'AcmeWorkerContract';

        RustBridge::registerSidecarModule(new SidecarModuleDefinition(
            name: 'acme-worker-module',
            factory: fn (Application $app, SidecarTransportInterface $transport): object => new class($transport)
            {
                public function __construct(private SidecarTransportInterface $transport) {}

                /** @return array<string, mixed> */
                public function ping(): array
                {
                    return $this->transport->call('system', 'health', [], idempotent: true);
                }
            },
            contract: $contract,
            sidecarConnection: 'acme-worker',
            package: 'acme/laravel-rust-worker',
        ));

        $client = $this->app->make($contract);
        $health = $client->ping();

        expect($health['status'])->toBe('ok')
            ->and($health['auth_enabled'])->toBeTrue();

        $diagnostics = RustBridge::diagnostics(probeSidecar: false);
        expect($diagnostics->sidecars)->toHaveKey('acme-worker')
            ->and($diagnostics->sidecars['acme-worker']['auth_configured'])->toBeTrue()
            ->and($diagnostics->sidecars['acme-worker']['circuit_breaker_enabled'])->toBeTrue();

        $this->artisan('rust-bridge:status', ['--no-probe' => true])
            ->expectsOutputToContain('Sidecar [acme-worker]')
            ->expectsOutputToContain('Registered Rust modules')
            ->expectsOutputToContain('acme/laravel-rust-worker')
            ->assertSuccessful();
    } finally {
        $sidecar->stop();
    }
});

it('supports custom RustModuleDefinition transports without modifying BridgeManager (Open/Closed)', function (): void {
    $custom = new class implements RustModuleDefinition
    {
        public function name(): string
        {
            return 'acme-wasm-sandbox';
        }

        public function transport(): string
        {
            return 'wasm';
        }

        public function contract(): ?string
        {
            return 'AcmeWasmContract';
        }

        public function package(): ?string
        {
            return 'acme/laravel-rust-wasm';
        }

        public function resolve(Application $app, BridgeContext $context): object
        {
            return (object) ['transport' => 'wasm', 'ready' => true];
        }

        public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
        {
            return new ModuleDiagnostic(
                name: $this->name(),
                transport: $this->transport(),
                package: $this->package(),
                contract: $this->contract(),
                status: 'ready',
                detail: 'wasmtime runtime',
            );
        }
    };

    RustBridge::registerModule($custom);

    $resolved = $this->app->make('AcmeWasmContract');
    expect($resolved->transport)->toBe('wasm')
        ->and($resolved->ready)->toBeTrue()
        ->and(RustBridge::module('acme-wasm-sandbox')->transport)->toBe('wasm');

    $diagnostics = RustBridge::diagnostics(probeSidecar: false);
    $found = array_values(array_filter(
        $diagnostics->modules,
        static fn (ModuleDiagnostic $m): bool => $m->name === 'acme-wasm-sandbox',
    ));

    expect($found)->toHaveCount(1)
        ->and($found[0]->transport)->toBe('wasm')
        ->and($found[0]->detail)->toBe('wasmtime runtime');
});
