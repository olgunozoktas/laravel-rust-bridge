<?php

declare(strict_types=1);

use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

it('samples fresh clock after slow failure so cooldown starts when failure finishes', function (): void {
    $now = 100.0;
    $inner = new class($now) implements \Olgun\RustBridge\Contracts\SidecarTransportInterface
    {
        public function __construct(private float &$clock) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            // Simulate a 30-second socket timeout before failing.
            $this->clock += 30.0;

            throw \Olgun\RustBridge\Exceptions\SidecarTransportException::timeout('tcp://127.0.0.1:1', 30.0, $module, $action);
        }

        public function disconnect(): void {}
    };

    $breaker = new CircuitBreakerTransport(
        $inner,
        failureThreshold: 1,
        cooldownSeconds: 10.0,
        clock: function () use (&$now): float {
            return $now;
        },
    );

    try {
        $breaker->call('mod', 'act');
    } catch (\Olgun\RustBridge\Exceptions\SidecarTransportException) {
    }

    // At t=130.0 (right after the 30s timeout), the 10s cooldown must still be open until t=140.0.
    expect($breaker->isOpen())->toBeTrue();
    $now = 139.5;
    expect($breaker->isOpen())->toBeTrue();
    $now = 140.1;
    expect($breaker->isOpen())->toBeFalse();
});

it('verifies AnTT-proved PHP transport helpers at runtime', function (): void {
    expect(CircuitBreakerTransport::effectiveFailureThreshold(0))->toBe(1);
    expect(CircuitBreakerTransport::effectiveFailureThreshold(5))->toBe(5);

    expect(SidecarTransport::effectiveMaxResponseBytes(0))->toBe(1);
    expect(SidecarTransport::effectiveMaxResponseBytes(65536))->toBe(65536);

    expect(PipelinedExchange::effectiveLineLimit(0))->toBe(1);
    expect(PipelinedExchange::effectiveLineLimit(4096))->toBe(4096);

    expect(PipelinedExchange::clampMicros(0))->toBe(1);
    expect(PipelinedExchange::clampMicros(500))->toBe(500);
});
