<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\ContainerInspector;

it('Wave50 HIGH #1 & PERF #6: Octane root extender wraps once, never kills root socket, applies to tenant configs, memoizes sandbox base, and preserves root SidecarPipelineInterface', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', false);

    $rootBase = $root->make(SidecarTransport::class);
    $wrapCalls = 0;
    $decoratorDisconnects = 0;

    $root->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner) use (&$wrapCalls, &$decoratorDisconnects): SidecarTransportInterface {
            $wrapCalls++;

            return new class($inner, $decoratorDisconnects) implements SidecarTransportInterface
            {
                public int $depth;

                public function __construct(
                    public readonly SidecarTransportInterface $inner,
                    private int &$disconnects,
                ) {
                    $this->depth = property_exists($inner, 'depth') ? ($inner->depth + 1) : 1;
                }

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return $this->inner->call($module, $action, $payload, $idempotent);
                }

                public function disconnect(): void
                {
                    $this->disconnects++;
                    $this->inner->disconnect();
                }
            };
        },
    );

    expect(ContainerInspector::hasAnyExtenders($root, SidecarTransportInterface::class))->toBeTrue();

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);

    // 1. Matching sandbox: root extender wraps root base ONCE (never double-wrapped) and RequestTerminated never disconnects root base.
    $sandboxMatching = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxMatching]]);
    $resolvedMatching = $sandboxMatching->make(SidecarTransportInterface::class);
    expect($resolvedMatching->depth)->toBe(1)
        ->and($resolvedMatching->inner)->toBe($rootBase)
        ->and($wrapCalls)->toBe(1);

    // Connection('default', $sandbox) reuses root-backed wrapper without double-wrapping.
    $viaManager = $manager->connection('default', $sandboxMatching);
    expect($viaManager->depth)->toBe(1)
        ->and($viaManager->inner)->toBe($rootBase);

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxMatching]]);
    expect($decoratorDisconnects)->toBe(0, 'RequestTerminated must NEVER disconnect a root-backed extender wrapper');

    // 2. Tenant-overridden sandbox: root extender STILL runs ONCE (not bypassed!) over an isolated memoized base, and RequestTerminated disconnects it.
    $sandboxTenant = clone $root;
    $sandboxTenant->instance('config', clone $root['config']);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxTenant]]);
    $sandboxTenant['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7899');

    $tenant1 = $sandboxTenant->make(SidecarTransportInterface::class);
    $tenant2 = $sandboxTenant->make(SidecarTransportInterface::class);
    expect($tenant1->depth)->toBe(1)
        ->and($tenant1->inner)->not->toBe($rootBase)
        ->and($tenant2->inner)->toBe($tenant1->inner, 'PERF #6: repeated sandbox resolutions must reuse memoized isolated base');

    $tenantViaMgr = $manager->connection('default', $sandboxTenant);
    expect($tenantViaMgr->depth)->toBe(1)
        ->and($tenantViaMgr->inner)->toBe($tenant1->inner);

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxTenant]]);
    expect($decoratorDisconnects)->toBeGreaterThanOrEqual(1, 'Tenant-isolated extender wrapper must disconnect on RequestTerminated');

    // 3. Explicit $root->instance(SidecarPipelineInterface::class, $custom) survives RequestReceived on sandboxes.
    $customPipeline = new class implements SidecarPipelineInterface
    {
        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return ['custom' => true];
        }

        public function callMany(array $calls, bool $idempotent = false): array
        {
            return [];
        }

        public function disconnect(): void {}
    };
    $root->instance(SidecarPipelineInterface::class, $customPipeline);
    $sandboxPipeline = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxPipeline]]);
    expect($sandboxPipeline->make(SidecarPipelineInterface::class))->toBe($customPipeline);
});

it('Wave50 HIGH #2: Octane sandbox null revocation of boot-time registerSidecar() fails closed', function (): void {
    /** @var Application $root */
    $root = $this->app;
    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);
    $manager->register('billing', SidecarEndpointConfig::fromArray([
        'endpoint' => 'tcp://127.0.0.1:7901',
    ]));

    // Unmodified sandbox still inherits boot-time registered sidecar.
    $sandboxInherit = clone $root;
    $sandboxInherit->instance('config', clone $root['config']);
    expect($manager->connection('billing', $sandboxInherit))->toBe($manager->connection('billing', $root));

    // Tenant setting `rust_bridge.sidecars.billing = null` MUST fail closed.
    $sandboxRevokeKey = clone $root;
    $sandboxRevokeKey->instance('config', clone $root['config']);
    $sandboxRevokeKey['config']->set('rust_bridge.sidecars.billing', null);
    expect(fn () => $manager->connection('billing', $sandboxRevokeKey))
        ->toThrow(InvalidArgumentException::class, 'billing');

    // Tenant wiping `rust_bridge.sidecars = null` MUST also fail closed.
    $sandboxRevokeAll = clone $root;
    $sandboxRevokeAll->instance('config', clone $root['config']);
    $sandboxRevokeAll['config']->set('rust_bridge.sidecars', null);
    expect(fn () => $manager->connection('billing', $sandboxRevokeAll))
        ->toThrow(InvalidArgumentException::class, 'billing');
});

it('Wave50 HIGH #3: PHP HttpBatchRequest redacts tab-split and punctuation-embedded URL credentials without breaking prose emails', function (): void {
    $secretCases = [
        "https://alice\t(secret)@example.com/v1",
        "https://alice\tp,1@example.com/v1",
        "https://alice\tfoo;bar@example.com/v1",
        'https://alice:pass (1)@example.com/v1',
        'https://alice:8080 foo,bar@example.com/v1',
        'https://alice:secret\\foo@example.com/v1',
    ];
    foreach ($secretCases as $url) {
        $redacted = HttpBatchRequest::redactUrlCredentials($url);
        expect($redacted)->not->toContain('alice')
            ->and($redacted)->not->toContain('secret')
            ->and($redacted)->toContain('example.com/v1');
    }

    // Benign prose emails after a pathless URL remain untouched.
    $prose = 'error connecting to https://api.service.internal (contact ops@example.com for help)';
    expect(HttpBatchRequest::redactUrlCredentials($prose))->toBe($prose);
});
