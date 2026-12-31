<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Sidecar\SidecarManager;

it('Wave52 HIGH #2: Octane mid-request tenant config override bypasses cached root-backed extender wrapper', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.auth_token', 'root-secret');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', false);

    $root->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner): SidecarTransportInterface {
            return new class($inner) implements SidecarTransportInterface
            {
                public bool $disconnected = false;

                public function __construct(public readonly SidecarTransportInterface $inner) {}

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return $this->inner->call($module, $action, $payload, $idempotent);
                }

                public function disconnect(): void
                {
                    $this->disconnected = true;
                    $this->inner->disconnect();
                }
            };
        },
    );

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);

    $sandbox = clone $root;
    $sandbox->instance('config', clone $root['config']);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandbox]]);

    // Early resolution before tenant middleware caches root-backed wrapper
    $before = $manager->connection('default', $sandbox);
    expect($before->inner->__debugInfo()['endpoint'])->toBe('tcp://127.0.0.1:7878');

    // Tenant middleware overrides endpoint and auth token mid-request
    $sandbox['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:9999');
    $sandbox['config']->set('rust_bridge.sidecar.auth_token', 'tenant-secret');

    $afterManager = $manager->connection('default', $sandbox);
    $afterMake = $sandbox->make(SidecarTransportInterface::class);

    expect($afterManager->inner->__debugInfo()['endpoint'])->toBe('tcp://127.0.0.1:9999');
    expect($afterMake->inner->__debugInfo()['endpoint'])->toBe('tcp://127.0.0.1:9999');
    expect($afterManager->inner)->not->toBe($before->inner);

    // RequestTerminated disconnects tenant transport without disconnecting root-backed wrapper
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox]]);
    expect($afterManager->disconnected)->toBeTrue();
    expect($before->disconnected)->toBeFalse();
});

it('Wave52 MEDIUM #3: custom non-shared SidecarTransportInterface in sandbox is still disconnected on RequestTerminated after root-backed default resolution', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', false);

    $root->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner): SidecarTransportInterface {
            return new class($inner) implements SidecarTransportInterface
            {
                public bool $disconnected = false;

                public function __construct(public readonly SidecarTransportInterface $inner) {}

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return [];
                }

                public function disconnect(): void
                {
                    $this->disconnected = true;
                }
            };
        },
    );

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);

    $sandbox = clone $root;
    $sandbox->instance('config', clone $root['config']);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandbox]]);

    // Resolve default (root-backed) transport first
    $defaultWrapper = $manager->connection('default', $sandbox);

    // Now resolve an unrelated custom non-shared SidecarTransportInterface in the same sandbox
    $custom = new class implements SidecarTransportInterface
    {
        public bool $disconnected = false;

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return [];
        }

        public function disconnect(): void
        {
            $this->disconnected = true;
        }
    };
    $sandbox->bind('tenant.custom.transport', static fn (): SidecarTransportInterface => $custom);
    $resolvedCustom = $sandbox->make('tenant.custom.transport');
    expect($resolvedCustom)->toBe($custom);

    // RequestTerminated MUST disconnect the custom sandbox transport, NOT the root-backed wrapper
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox]]);
    expect($custom->disconnected)->toBeTrue();
    expect($defaultWrapper->disconnected)->toBeFalse();
});

it('Wave52 MEDIUM #4: PHP HttpBatchRequest & HttpBatchResponse redact malformed CRLF+space userinfo while preserving prose emails', function (): void {
    foreach ([
        "https://alice:supersecret\r\npa ss@example.com/v1" => 'https://example.com/v1',
        "https://alice:supersecret\r\n @example.com/v1" => 'https://example.com/v1',
        "https://alice:supersecret\n pa ss@example.com/v1" => 'https://example.com/v1',
    ] as $raw => $expected) {
        expect(HttpBatchRequest::redactUrlCredentials($raw))->toBe($expected);
        $resp = new HttpBatchResponse(
            key: 'k',
            ok: false,
            status: null,
            url: $raw,
            headers: [],
            body: null,
            errorKind: 'policy_blocked',
            errorMessage: "blocked {$raw}",
            durationMs: 1.0,
        );
        expect($resp->__debugInfo()['url'])->toBe($expected);
        expect($resp->__debugInfo()['url'])->not->toContain('supersecret');
        expect($resp->__debugInfo()['errorMessage'])->not->toContain('supersecret');
    }

    $prose = "failed on https://api.service.internal\r\n\tcontact ops@example.com";
    expect(HttpBatchRequest::redactUrlCredentials($prose))->toBe($prose);
});
