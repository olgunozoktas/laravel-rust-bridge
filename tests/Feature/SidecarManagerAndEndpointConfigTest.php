<?php

declare(strict_types=1);

use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;

it('refuses an empty sidecar endpoint', function (): void {
    expect(fn () => new SidecarEndpointConfig(' '))
        ->toThrow(InvalidArgumentException::class, 'Sidecar endpoint cannot be empty.');
});

it('reads an endpoint config array with nested or flat circuit breaker keys and safe defaults', function (): void {
    $defaults = SidecarEndpointConfig::fromArray([]);
    expect($defaults->endpoint)->toBe('tcp://127.0.0.1:7878')
        ->and($defaults->authToken)->toBeNull()
        ->and($defaults->connectTimeoutSeconds)->toBe(2.0)
        ->and($defaults->readTimeoutSeconds)->toBe(30.0)
        ->and($defaults->persistent)->toBeTrue()
        ->and($defaults->circuitBreakerEnabled)->toBeFalse()
        ->and($defaults->circuitBreakerFailureThreshold)->toBe(5)
        ->and($defaults->circuitBreakerCooldownSeconds)->toBe(10.0);

    $flat = SidecarEndpointConfig::fromArray([
        'endpoint' => 'unix:///run/acme.sock',
        'auth_token' => '   ',
        'persistent' => false,
        'circuit_breaker_enabled' => true,
        'circuit_breaker_failure_threshold' => '3',
        'circuit_breaker_cooldown_seconds' => '1.5',
    ]);
    expect($flat->authToken)->toBeNull()
        ->and($flat->hasAuthToken())->toBeFalse()
        ->and($flat->persistent)->toBeFalse()
        ->and($flat->circuitBreakerEnabled)->toBeTrue()
        ->and($flat->circuitBreakerFailureThreshold)->toBe(3)
        ->and($flat->circuitBreakerCooldownSeconds)->toBe(1.5);

    $nested = SidecarEndpointConfig::fromArray([
        'auth_token' => 's3cret',
        'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 2, 'cooldown_seconds' => 4.0],
        'circuit_breaker_failure_threshold' => 99,
    ]);
    expect($nested->hasAuthToken())->toBeTrue()
        ->and($nested->circuitBreakerFailureThreshold)->toBe(2)
        ->and($nested->circuitBreakerCooldownSeconds)->toBe(4.0);
});

it('redacts the auth token of an endpoint config in debug output', function (): void {
    $config = new SidecarEndpointConfig('tcp://127.0.0.1:1', authToken: 'top-secret-token');

    $dump = print_r($config, true);

    expect($dump)->not->toContain('top-secret-token')
        ->and($config->__debugInfo()['authToken'])->toBe('[REDACTED]')
        ->and((new SidecarEndpointConfig('tcp://127.0.0.1:1'))->__debugInfo()['authToken'])->toBeNull();
});

it('refuses to register a named sidecar called default or with an empty name', function (string $name): void {
    $manager = new SidecarManager($this->app);

    expect(fn () => $manager->register($name, new SidecarEndpointConfig('tcp://127.0.0.1:1')))
        ->toThrow(InvalidArgumentException::class, 'Named sidecar connection cannot be empty or "default".');
})->with(['default', '', '  ']);

it('names the missing connection and both ways to register it', function (): void {
    $manager = new SidecarManager($this->app);

    expect(fn () => $manager->connection('ghost'))
        ->toThrow(InvalidArgumentException::class, 'Sidecar connection "ghost" is not registered. Register it via RustBridge::registerSidecar() or config/rust_bridge.php under `sidecars.ghost`.');
});

it('keeps one transport per connection, and a new one after the connection is registered again', function (): void {
    $manager = new SidecarManager($this->app);
    $manager->register('acme', new SidecarEndpointConfig('tcp://127.0.0.1:1'));

    $first = $manager->connection('acme');
    expect($manager->connection('acme'))->toBe($first)
        ->and($first)->toBeInstanceOf(SidecarTransport::class);

    $manager->register('acme', new SidecarEndpointConfig('tcp://127.0.0.1:2', circuitBreakerEnabled: true));
    $second = $manager->connection('acme');

    expect($second)->not->toBe($first)
        ->and($second)->toBeInstanceOf(CircuitBreakerTransport::class);
});

it('returns the container transport for the default connection', function (): void {
    $manager = new SidecarManager($this->app);

    expect($manager->connection('default'))->toBeInstanceOf(SidecarTransportInterface::class)
        ->and($manager->connection())->toBeInstanceOf(SidecarTransport::class);

    config()->set('rust_bridge.sidecar.circuit_breaker.enabled', true);

    expect($manager->connection('default'))->toBeInstanceOf(CircuitBreakerTransport::class);
});

it('lists registered and configured named sidecars in name order without probing', function (): void {
    config()->set('rust_bridge.sidecars', [
        'zeta' => ['endpoint' => 'tcp://127.0.0.1:3', 'auth_token' => 'k'],
        'default' => ['endpoint' => 'tcp://127.0.0.1:4'],
        'broken' => 'not-an-array',
        'alpha' => ['endpoint' => 'tcp://127.0.0.1:5'],
    ]);
    $manager = new SidecarManager($this->app);
    // Registered out of name order: the list must still come back sorted.
    $manager->register('mid', new SidecarEndpointConfig('tcp://127.0.0.1:7'));
    $manager->register('alpha', new SidecarEndpointConfig('tcp://127.0.0.1:6', circuitBreakerEnabled: true));

    $probed = $manager->probeNamedConnections(false);

    expect(array_keys($probed))->toBe(['alpha', 'mid', 'zeta'])
        ->and($probed['alpha'])->toBe([
            'endpoint' => 'tcp://127.0.0.1:6',
            'auth_configured' => false,
            'circuit_breaker_enabled' => true,
            'health' => null,
            'error' => null,
        ])
        ->and($probed['zeta']['auth_configured'])->toBeTrue();
});

it('records the health of a live named sidecar and the error of a dead one', function (): void {
    $stub = Endpoints::scripted();
    try {
        $manager = new SidecarManager($this->app);
        $manager->register('live', new SidecarEndpointConfig($stub->readyEndpoint));
        $manager->register('dead', new SidecarEndpointConfig(Endpoints::closedTcp(), connectTimeoutSeconds: 0.5));

        $probed = $manager->probeNamedConnections(true);

        expect($probed['live']['health'])->toBeArray()
            ->and($probed['live']['health']['conn'])->toBe(1)
            ->and($probed['live']['error'])->toBeNull()
            ->and($probed['dead']['health'])->toBeNull()
            ->and($probed['dead']['error'])->toContain('Could not connect to the Rust sidecar');
    } finally {
        $stub->stop();
    }
});
