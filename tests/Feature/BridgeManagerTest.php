<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Tests\Support\Endpoints;

/**
 * A module definition with a fixed name, contract and resolved object.
 */
function fixedModule(string $name, object $instance, ?string $contract = null): RustModuleDefinition
{
    return new class($name, $instance, $contract) implements RustModuleDefinition
    {
        public function __construct(
            private readonly string $moduleName,
            private readonly object $instance,
            private readonly ?string $moduleContract,
        ) {}

        public function name(): string
        {
            return $this->moduleName;
        }

        public function transport(): string
        {
            return 'fixed';
        }

        public function contract(): ?string
        {
            return $this->moduleContract;
        }

        public function package(): ?string
        {
            return null;
        }

        public function resolve(Application $app, BridgeContext $context): object
        {
            return $this->instance;
        }

        public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
        {
            return new ModuleDiagnostic($this->moduleName, 'fixed', null, $this->moduleContract, 'ready', 'fixed');
        }
    };
}

it('names the module when an unknown module is resolved', function (): void {
    $bridge = new BridgeManager($this->app);

    expect(fn () => $bridge->module('ghost'))
        ->toThrow(InvalidArgumentException::class, 'Rust bridge module "ghost" is not registered.');
});

it('lists modules in name order, and a second registration of a name replaces the first', function (): void {
    $bridge = new BridgeManager($this->app);
    $first = new stdClass;
    $second = new stdClass;

    $bridge->registerModule(fixedModule('zeta', new stdClass))
        ->registerModule(fixedModule('alpha', $first))
        ->registerModule(fixedModule('alpha', $second));

    expect($bridge->registeredModules())->toBe(['alpha', 'zeta'])
        ->and($bridge->module('alpha'))->toBe($second)
        ->and($bridge->hasModule('zeta'))->toBeTrue()
        ->and($bridge->hasModule('ghost'))->toBeFalse();
});

it('binds the contract of a module in the container', function (): void {
    $instance = new ArrayObject([1, 2, 3]);
    $this->app->make(BridgeManager::class)->registerModule(fixedModule('counter', $instance, Countable::class));

    expect($this->app->make(Countable::class))->toBe($instance);
});

it('reports config, auth and breaker state without a probe', function (): void {
    config()->set('rust_bridge.native.backend', 'PHP');
    config()->set('rust_bridge.sidecar.endpoint', 'unix:///run/acme.sock');
    config()->set('rust_bridge.sidecar.auth_token', '   ');
    config()->set('rust_bridge.sidecar.circuit_breaker.enabled', true);
    $bridge = new BridgeManager($this->app);
    $bridge->registerModule(fixedModule('alpha', new stdClass));

    $diagnostics = $bridge->diagnostics(probeSidecar: false);

    expect($diagnostics->configuredMode)->toBe(BackendMode::Php)
        ->and($diagnostics->sidecarEndpoint)->toBe('unix:///run/acme.sock')
        ->and($diagnostics->sidecarAuthConfigured)->toBeFalse()
        ->and($diagnostics->circuitBreakerEnabled)->toBeTrue()
        ->and($diagnostics->sidecarHealth)->toBeNull()
        ->and($diagnostics->sidecarError)->toBeNull()
        ->and($diagnostics->modules)->toHaveCount(1)
        ->and($diagnostics->modules[0]->name)->toBe('alpha');

    config()->set('rust_bridge.sidecar.auth_token', 'k');
    expect($bridge->diagnostics(probeSidecar: false)->sidecarAuthConfigured)->toBeTrue();
});

it('records the error of an unreachable default sidecar in the diagnostics', function (): void {
    config()->set('rust_bridge.sidecar.endpoint', Endpoints::closedTcp());
    config()->set('rust_bridge.sidecar.connect_timeout_seconds', 0.5);

    $diagnostics = (new BridgeManager($this->app))->diagnostics();

    expect($diagnostics->sidecarHealth)->toBeNull()
        ->and($diagnostics->sidecarError)->toContain('Could not connect to the Rust sidecar');
});
