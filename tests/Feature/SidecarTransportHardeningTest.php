<?php

declare(strict_types=1);

use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

function scriptedSidecar(): ProcessHelper
{
    return ProcessHelper::startAndWaitReady([PHP_BINARY, dirname(__DIR__).'/Support/scripted_sidecar.php']);
}

it('hardening: reconnects after a response with another request id', function (): void {
    $stub = scriptedSidecar();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);
        expect($transport->call('t', 'ok')['conn'])->toBe(1);
        expect(fn () => $transport->call('t', 'wrong_id'))->toThrow(SidecarTransportException::class, 'Mismatched response ID');
        // The desynchronised socket was closed, so the next call uses a new connection.
        expect($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('hardening: refuses a response line without its newline', function (): void {
    $stub = scriptedSidecar();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);
        expect(fn () => $transport->call('t', 'partial', [], idempotent: true))
            ->toThrow(SidecarTransportException::class, 'in the middle of a response line');
        expect($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('hardening: refuses a response line over the size limit and reconnects', function (): void {
    $stub = scriptedSidecar();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, maxResponseBytes: 100_000);
        expect($transport->call('t', 'huge', ['bytes' => 50_000])['conn'])->toBe(1);
        expect(fn () => $transport->call('t', 'huge', ['bytes' => 300_000]))
            ->toThrow(SidecarTransportException::class, 'exceeds the 100000 byte limit');
        expect($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('hardening: request errors never open the circuit breaker', function (): void {
    $stub = scriptedSidecar();
    try {
        $breaker = new CircuitBreakerTransport(new SidecarTransport(endpoint: $stub->readyEndpoint), failureThreshold: 1);

        // The sidecar's own MALFORMED_JSON reply (empty id) is an RPC error of this request, not a transport failure.
        try {
            $breaker->call('t', 'rejected');
            $this->fail('expected an exception');
        } catch (SidecarTransportException $exception) {
            expect($exception->isTransportFailure())->toBeFalse()
                ->and($exception->getMessage())->toContain('MALFORMED_JSON');
        }
        expect($breaker->isOpen())->toBeFalse();

        // A payload that PHP cannot encode never reaches the sidecar.
        try {
            $breaker->call('t', 'ok', ['bad' => "\xB1\x31"]);
            $this->fail('expected an exception');
        } catch (SidecarTransportException $exception) {
            expect($exception->isTransportFailure())->toBeFalse();
        }
        expect($breaker->isOpen())->toBeFalse()
            ->and($breaker->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('hardening: the auth token is a sensitive parameter', function (): void {
    $parameter = new ReflectionParameter([SidecarTransport::class, '__construct'], 'authToken');
    expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});
