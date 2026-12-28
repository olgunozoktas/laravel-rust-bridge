<?php

declare(strict_types=1);

use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

/**
 * Calls the breaker and returns the exception it throws, or null on success.
 */
function breakerCall(CircuitBreakerTransport $breaker): ?Throwable
{
    try {
        $breaker->call('mod', 'act');
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

function transportDown(): SidecarTransportException
{
    return SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'refused');
}

it('opens after the threshold of consecutive transport failures and then fails fast without a call', function (): void {
    $now = 100.0;
    $inner = new RecordingTransport([transportDown(), transportDown(), transportDown()]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 3, cooldownSeconds: 10.0, clock: function () use (&$now): float {
        return $now;
    });

    breakerCall($breaker);
    breakerCall($breaker);
    expect($breaker->isOpen())->toBeFalse();

    breakerCall($breaker);
    expect($breaker->isOpen())->toBeTrue()
        ->and($inner->calls)->toHaveCount(3);

    $now = 104.0;
    $open = breakerCall($breaker);
    expect($open)->toBeInstanceOf(SidecarTransportException::class)
        ->and($open->getMessage())->toContain('circuit breaker is open for mod.act')
        ->and($open->context()['retry_after_seconds'])->toBe(6.0)
        ->and($open->isTransportFailure())->toBeTrue()
        ->and($inner->calls)->toHaveCount(3);
});

it('lets one probe through after the cooldown, and a success closes the circuit', function (): void {
    $now = 0.0;
    $inner = new RecordingTransport([transportDown(), ['ok' => 1]]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 1, cooldownSeconds: 5.0, clock: function () use (&$now): float {
        return $now;
    });

    breakerCall($breaker);
    $now = 4.99;
    expect($breaker->isOpen())->toBeTrue();

    $now = 5.0;
    expect($breaker->isOpen())->toBeFalse()
        ->and($breaker->call('mod', 'act'))->toBe(['ok' => 1])
        ->and($inner->calls)->toHaveCount(2);
});

it('counts only consecutive failures: a success between them resets the count', function (): void {
    $inner = new RecordingTransport([transportDown(), transportDown(), ['ok' => 1], transportDown(), transportDown()]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 3);

    for ($i = 0; $i < 5; $i++) {
        breakerCall($breaker);
    }

    expect($breaker->isOpen())->toBeFalse()
        ->and($inner->calls)->toHaveCount(5);
});

it('opens again at once when the probe after the cooldown fails', function (): void {
    $now = 0.0;
    $inner = new RecordingTransport([transportDown(), transportDown(), transportDown()]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 2, cooldownSeconds: 5.0, clock: function () use (&$now): float {
        return $now;
    });

    breakerCall($breaker);
    breakerCall($breaker);
    expect($breaker->isOpen())->toBeTrue();

    $now = 6.0;
    breakerCall($breaker);
    expect($breaker->isOpen())->toBeTrue()
        ->and($inner->calls)->toHaveCount(3);
});

it('never counts RPC errors, request errors or other exceptions as transport failures', function (): void {
    $inner = new RecordingTransport([
        SidecarTransportException::rpcError('mod', 'act', 'INVALID_INPUT', 'no'),
        SidecarTransportException::invalidRequest('tcp://h:1', 'bad json'),
        new RuntimeException('bug in a module adapter'),
    ]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 1);

    expect(breakerCall($breaker))->toBeInstanceOf(SidecarTransportException::class)
        ->and(breakerCall($breaker))->toBeInstanceOf(SidecarTransportException::class)
        ->and(breakerCall($breaker))->toBeInstanceOf(RuntimeException::class)
        ->and($breaker->isOpen())->toBeFalse();
});

it('treats a threshold under 1 as 1 and a cooldown under 0.1 s as 0.1 s', function (): void {
    $now = 50.0;
    $inner = new RecordingTransport([transportDown()]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 0, cooldownSeconds: 0.01, clock: function () use (&$now): float {
        return $now;
    });

    breakerCall($breaker);
    expect($breaker->isOpen())->toBeTrue();

    $now = 50.09;
    expect($breaker->isOpen())->toBeTrue();

    $now = 50.1;
    expect($breaker->isOpen())->toBeFalse();
});

it('passes the payload and the idempotent flag through, and closes on reset()', function (): void {
    $inner = new RecordingTransport([transportDown(), ['done' => true]]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 1);

    breakerCall($breaker);
    expect($breaker->isOpen())->toBeTrue();

    $breaker->reset();
    expect($breaker->isOpen())->toBeFalse()
        ->and($breaker->call('acme', 'run', ['n' => 2], idempotent: true))->toBe(['done' => true])
        ->and($inner->calls[1])->toBe(['module' => 'acme', 'action' => 'run', 'payload' => ['n' => 2], 'idempotent' => true]);

    $breaker->disconnect();
    expect($inner->disconnects)->toBe(2);
});
