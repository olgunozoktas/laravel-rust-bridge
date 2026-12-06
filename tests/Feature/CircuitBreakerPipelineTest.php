<?php

declare(strict_types=1);

use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

it('pipeline: the circuit breaker counts a batch with a transport failure as one failure', function (): void {
    $stub = Endpoints::scripted();
    try {
        $breaker = new CircuitBreakerTransport(new SidecarTransport(endpoint: $stub->readyEndpoint), failureThreshold: 2);

        // RPC errors are request errors: they never count.
        $breaker->callMany([new SidecarCall('t', 'rpc_error'), new SidecarCall('t', 'rpc_error')]);
        $breaker->callMany([new SidecarCall('t', 'rpc_error')]);
        expect($breaker->isOpen())->toBeFalse();

        // Two failed replies in one batch are one failure. The batch went through the pipelined transport.
        $replies = $breaker->callMany([new SidecarCall('t', 'close'), new SidecarCall('t', 'ok')]);
        expect($breaker->isOpen())->toBeFalse()
            ->and($replies[1]->error()?->getMessage())->toContain('No reply: an earlier call of this pipelined batch');

        // A clean batch resets the count.
        $breaker->callMany([new SidecarCall('t', 'ok')]);
        $breaker->callMany([new SidecarCall('t', 'close')]);
        expect($breaker->isOpen())->toBeFalse();

        $breaker->callMany([new SidecarCall('t', 'close')]);
        expect($breaker->isOpen())->toBeTrue()
            ->and(fn () => $breaker->callMany([new SidecarCall('t', 'ok')]))
            ->toThrow(SidecarTransportException::class, 'circuit breaker is open for t.ok');
    } finally {
        $stub->stop();
    }
});

it('pipeline: the circuit breaker opens when the batch cannot connect', function (): void {
    $breaker = new CircuitBreakerTransport(
        new SidecarTransport(endpoint: Endpoints::closedTcp(), connectTimeoutSeconds: 0.5),
        failureThreshold: 1,
    );

    expect(fn () => $breaker->callMany([new SidecarCall('t', 'ok')]))
        ->toThrow(SidecarTransportException::class, 'Could not connect')
        ->and($breaker->isOpen())->toBeTrue();
});

it('pipeline: the circuit breaker refuses an item that is not a SidecarCall before it calls the inner transport', function (): void {
    $inner = new RecordingTransport;
    $breaker = new CircuitBreakerTransport($inner);

    expect(fn () => $breaker->callMany([new SidecarCall('t', 'a'), 'not a call']))
        ->toThrow(InvalidArgumentException::class, 'callMany() item 1 is not a')
        ->and($inner->calls)->toBe([])
        ->and($breaker->callMany([]))->toBe([]);
});

it('pipeline: the circuit breaker runs the calls one by one on a transport that cannot pipeline', function (): void {
    $inner = new RecordingTransport([
        ['n' => 1],
        SidecarTransportException::rpcError('t', 'b', 'INVALID_INPUT', 'bad'),
        SidecarTransportException::protocolError('stub', 'gone'),
        ['n' => 4],
    ]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 1);

    $replies = $breaker->callMany([
        new SidecarCall('t', 'a', ['x' => 1]),
        new SidecarCall('t', 'b'),
        new SidecarCall('t', 'c'),
        new SidecarCall('t', 'd'),
    ], idempotent: true);

    expect($replies[0]->result())->toBe(['n' => 1])
        ->and($replies[1]->error()?->context()['error_code'] ?? null)->toBe('INVALID_INPUT')
        ->and($replies[2]->error()?->getMessage())->toContain('gone')
        // After the transport failure the last call is not sent; it gets the same failure.
        ->and($replies[3]->error())->toBe($replies[2]->error())
        ->and(array_column($inner->calls, 'action'))->toBe(['a', 'b', 'c'])
        ->and($inner->calls[0]['payload'])->toBe(['x' => 1])
        ->and($inner->calls[0]['idempotent'])->toBeTrue()
        ->and($breaker->isOpen())->toBeTrue();
});
