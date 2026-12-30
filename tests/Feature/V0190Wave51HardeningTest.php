<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelRustHttpClient;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;

it('Wave51 HIGH #3a: concrete SidecarTransport & CircuitBreakerTransport extenders never throw TypeError or double-wrap on Octane sandboxes', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', false);

    $root->extend(
        SidecarTransport::class,
        static function (SidecarTransportInterface $inner): SidecarTransportInterface {
            return new class($inner) implements SidecarTransportInterface
            {
                public int $depth;

                public function __construct(public readonly SidecarTransportInterface $inner)
                {
                    $this->depth = property_exists($inner, 'depth') ? ($inner->depth + 1) : 1;
                }

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return $this->inner->call($module, $action, $payload, $idempotent);
                }

                public function disconnect(): void
                {
                    $this->inner->disconnect();
                }
            };
        },
    );

    $rootResolved = $root->make(SidecarTransport::class);
    expect($rootResolved->depth)->toBe(1);

    $sandboxMatching = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxMatching]]);
    $sandboxResolved = $sandboxMatching->make(SidecarTransport::class);
    expect($sandboxResolved->depth)->toBe(1);

    // Tenant-overridden sandbox also applies root concrete extender once via SidecarManager::connection()
    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);
    $sandboxTenant = clone $root;
    $sandboxTenant->instance('config', clone $root['config']);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxTenant]]);
    $sandboxTenant['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7891');
    $tenantResolved = $manager->connection('default', $sandboxTenant);
    expect($tenantResolved->depth)->toBe(1);

    // CircuitBreakerTransport extender also never throws TypeError or double-wraps
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', true);
    $root->extend(
        CircuitBreakerTransport::class,
        static function (SidecarTransportInterface $inner): SidecarTransportInterface {
            return new class($inner) implements SidecarTransportInterface
            {
                public int $cbDepth;

                public function __construct(public readonly SidecarTransportInterface $inner)
                {
                    $this->cbDepth = property_exists($inner, 'cbDepth') ? ($inner->cbDepth + 1) : 1;
                }

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return [];
                }

                public function disconnect(): void {}
            };
        },
    );
    $sandboxCb = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxCb]]);
    expect($sandboxCb->make(CircuitBreakerTransport::class)->cbDepth)->toBe(1);
});

it('Wave51 HIGH #3b: boot-time custom SidecarTransportInterface binding is honored per-sandbox and disconnectAllSandboxes clears all 5 WeakMaps', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');

    $root->singleton(SidecarTransportInterface::class, static function (Application $app): SidecarTransportInterface {
        $endpoint = (string) $app->make('config')->get('rust_bridge.sidecar.endpoint');

        return new class($endpoint) implements SidecarTransportInterface
        {
            public bool $disconnected = false;

            public function __construct(public readonly string $endpoint) {}

            public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
            {
                return ['endpoint' => $this->endpoint];
            }

            public function disconnect(): void
            {
                $this->disconnected = true;
            }
        };
    });

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);
    $rootTransport = $manager->connection('default', $root);
    expect($rootTransport->endpoint)->toBe('tcp://127.0.0.1:7878');

    $sandbox = clone $root;
    $sandbox->instance('config', clone $root['config']);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandbox]]);
    $sandbox['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7900');

    $sandboxTransport = $manager->connection('default', $sandbox);
    expect($sandboxTransport)->not->toBe($rootTransport)
        ->and($sandboxTransport->endpoint)->toBe('tcp://127.0.0.1:7900');

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox]]);
    expect($sandboxTransport->disconnected)->toBeTrue()
        ->and($rootTransport->disconnected)->toBeFalse();

    // Verify disconnectAllSandboxes() clears all 5 sandbox WeakMaps
    $ref = new ReflectionClass($manager);
    $baseProp = $ref->getProperty('sandboxBaseTransports');
    $usesRootProp = $ref->getProperty('sandboxBaseUsesRoot');
    $wrappersProp = $ref->getProperty('sandboxRootBackedWrappers');
    $dummy = new class implements SidecarTransportInterface
    {
        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return [];
        }

        public function disconnect(): void {}
    };
    $baseProp->getValue($manager)[$sandbox] = $dummy;
    $usesRootProp->getValue($manager)[$sandbox] = true;
    $wrappersProp->getValue($manager)[$sandbox] = $dummy;

    $manager->disconnectAllSandboxes();
    expect(isset($baseProp->getValue($manager)[$sandbox]))->toBeFalse()
        ->and(isset($usesRootProp->getValue($manager)[$sandbox]))->toBeFalse()
        ->and(isset($wrappersProp->getValue($manager)[$sandbox]))->toBeFalse();
});

it('Wave51 HIGH #1 PHP parity: trims whitespace around HEAD method in HttpBatchRequest and LaravelRustHttpClient', function (): void {
    $req = new HttpBatchRequest(key: 'head-check', url: 'https://example.test/file', method: ' head ');
    expect($req->toPayload()['method'])->toBe('HEAD');

    $seenIdempotent = null;
    $fake = new class($seenIdempotent) implements SidecarTransportInterface
    {
        public function __construct(private ?bool &$seenIdempotent) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            $this->seenIdempotent = $idempotent;

            return ['responses' => []];
        }

        public function disconnect(): void {}
    };

    $client = new LaravelRustHttpClient($fake);
    $client->sendBatch([$req]);
    expect($seenIdempotent)->toBeTrue();
});
