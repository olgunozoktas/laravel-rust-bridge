<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;

/**
 * @param  array<string, mixed>|null  $defaultHealth
 * @param  array<string, array{endpoint: string, auth_configured: bool, circuit_breaker_enabled: bool, health: array<string, mixed>|null, error: string|null}>  $named
 */
function sidecarModuleContext(Application $app, bool $probe, ?array $defaultHealth = null, array $named = []): BridgeContext
{
    return new BridgeContext(
        nativeExtensions: new NativeExtensionRegistry($app),
        sidecars: new SidecarManager($app),
        probeSidecars: $probe,
        defaultSidecarHealth: $defaultHealth,
        namedSidecars: $named,
    );
}

function acmeSidecarModule(string $connection = 'acme'): SidecarModuleDefinition
{
    return new SidecarModuleDefinition(
        name: 'acme-markdown',
        factory: fn (Application $app, SidecarTransportInterface $transport): object => (object) ['transport' => $transport],
        contract: Countable::class,
        sidecarConnection: $connection,
        package: 'acme/markdown',
    );
}

it('refuses an empty sidecar module name or connection name', function (): void {
    $factory = fn (): object => new stdClass;

    expect(fn () => new SidecarModuleDefinition(name: '', factory: $factory))
        ->toThrow(InvalidArgumentException::class, 'Sidecar module name cannot be empty.')
        ->and(fn () => new SidecarModuleDefinition(name: 'acme', factory: $factory, sidecarConnection: ' '))
        ->toThrow(InvalidArgumentException::class, 'Sidecar connection name cannot be empty.');
});

it('describes itself and gives its factory the transport of its own named connection', function (): void {
    $manager = new SidecarManager($this->app);
    $manager->register('acme', new SidecarEndpointConfig('tcp://127.0.0.1:9'));
    $context = new BridgeContext(new NativeExtensionRegistry($this->app), $manager);
    $definition = acmeSidecarModule();

    $resolved = $definition->resolve($this->app, $context);

    expect($resolved->transport)->toBe($manager->connection('acme'))
        ->and($definition->name())->toBe('acme-markdown')
        ->and($definition->transport())->toBe('sidecar')
        ->and($definition->contract())->toBe(Countable::class)
        ->and($definition->package())->toBe('acme/markdown');
});

it('reports a configured module and skips the probe when probing is off', function (): void {
    $diagnostic = acmeSidecarModule()->diagnose($this->app, sidecarModuleContext($this->app, probe: false));

    expect($diagnostic->status)->toBe('configured')
        ->and($diagnostic->detail)->toBe('sidecar:acme (probe skipped)')
        ->and($diagnostic->transport)->toBe('sidecar')
        ->and($diagnostic->contract)->toBe(Countable::class);
});

it('reports ready only when the sidecar health lists the module', function (): void {
    $named = fn (?array $health): array => [
        'acme' => ['endpoint' => 'tcp://x:1', 'auth_configured' => false, 'circuit_breaker_enabled' => false, 'health' => $health, 'error' => null],
    ];

    $ready = acmeSidecarModule()->diagnose($this->app, sidecarModuleContext($this->app, true, named: $named([
        'sidecar_version' => '0.3.4',
        'modules' => ['system', 'acme-markdown'],
    ])));
    expect($ready->status)->toBe('ready')
        ->and($ready->detail)->toBe('sidecar:acme (v0.3.4)');

    $missing = acmeSidecarModule()->diagnose($this->app, sidecarModuleContext($this->app, true, named: $named(['modules' => ['system']])));
    expect($missing->status)->toBe('not advertised')
        ->and($missing->detail)->toBe('sidecar:acme (vunknown)');

    $badList = acmeSidecarModule()->diagnose($this->app, sidecarModuleContext($this->app, true, named: $named(['modules' => 'acme-markdown'])));
    expect($badList->status)->toBe('not advertised');
});

it('reports an unreachable sidecar when the probe found no health', function (): void {
    $diagnostic = acmeSidecarModule()->diagnose($this->app, sidecarModuleContext($this->app, probe: true));

    expect($diagnostic->status)->toBe('unreachable')
        ->and($diagnostic->detail)->toBe('sidecar:acme unreachable');
});

it('reads the default sidecar health for a module on the default connection', function (): void {
    $context = sidecarModuleContext($this->app, true, defaultHealth: ['sidecar_version' => '1.0.0', 'modules' => ['acme-markdown']]);

    $diagnostic = acmeSidecarModule('default')->diagnose($this->app, $context);

    expect($diagnostic->status)->toBe('ready')
        ->and($diagnostic->detail)->toBe('sidecar:default (v1.0.0)')
        ->and($context->sidecarHealth('unknown-connection'))->toBeNull();
});
