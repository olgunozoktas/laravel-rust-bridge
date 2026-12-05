<?php

declare(strict_types=1);

use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

/**
 * Runs $test against a new scripted sidecar and always stops the stub.
 *
 * @param  Closure(ProcessHelper): void  $test
 */
function withScriptedStub(Closure $test): void
{
    $stub = Endpoints::scripted();
    try {
        $test($stub);
    } finally {
        $stub->stop();
    }
}

function catchSidecarError(Closure $call): SidecarTransportException
{
    try {
        $call();
    } catch (SidecarTransportException $exception) {
        return $exception;
    }

    throw new RuntimeException('expected SidecarTransportException');
}

it('raises a transport failure with the endpoint when the sidecar refuses the connection', function (): void {
    $endpoint = Endpoints::closedTcp();
    $transport = new SidecarTransport(endpoint: $endpoint, connectTimeoutSeconds: 0.5);

    $exception = catchSidecarError(fn () => $transport->call('system', 'health'));

    expect($exception->isTransportFailure())->toBeTrue()
        ->and($exception->getMessage())->toContain(sprintf('Could not connect to the Rust sidecar at "%s"', $endpoint))
        ->and($exception->context()['endpoint'])->toBe($endpoint)
        ->and($transport->__debugInfo()['connected'])->toBeFalse();
});

it('raises a timeout when the sidecar answers after the read timeout, and closes the socket', function (): void {
    withScriptedStub(function (ProcessHelper $stub): void {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, readTimeoutSeconds: 0.2);

        $exception = catchSidecarError(fn () => $transport->call('t', 'slow', ['ms' => 700]));

        expect($exception->isTransportFailure())->toBeTrue()
            ->and($exception->getMessage())->toContain('Timed out after 0.20s')
            ->and($exception->context())->toMatchArray(['module' => 't', 'action' => 'slow'])
            ->and($transport->__debugInfo()['connected'])->toBeFalse();

        // The late answer is never read as the reply of another request: a new transport gets a new connection.
        $fresh = new SidecarTransport(endpoint: $stub->readyEndpoint);
        expect($fresh->call('t', 'ok')['conn'])->toBe(2);
    });
});

it('raises an RPC error with its code and keeps the healthy connection open', function (): void {
    withScriptedStub(function (ProcessHelper $stub): void {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $exception = catchSidecarError(fn () => $transport->call('acme', 'rpc_error', ['code' => 'INVALID_INPUT', 'message' => 'width too big']));

        expect($exception->isTransportFailure())->toBeFalse()
            ->and($exception->getMessage())->toBe('Rust sidecar rejected acme.rpc_error [INVALID_INPUT]: width too big')
            ->and($exception->context()['error_code'])->toBe('INVALID_INPUT')
            ->and($transport->call('t', 'ok')['conn'])->toBe(1);

        $bare = catchSidecarError(fn () => $transport->call('acme', 'rpc_error'));
        expect($bare->getMessage())->toBe('Rust sidecar rejected acme.rpc_error [UNKNOWN_ERROR]: Unknown sidecar error');
    });
});

it('raises a protocol error and reconnects for each kind of bad reply', function (string $action, string $reason): void {
    withScriptedStub(function (ProcessHelper $stub) use ($action, $reason): void {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $exception = catchSidecarError(fn () => $transport->call('t', $action));

        expect($exception->isTransportFailure())->toBeTrue()
            ->and($exception->getMessage())->toContain($reason)
            ->and($transport->__debugInfo()['connected'])->toBeFalse()
            ->and($transport->call('t', 'ok')['conn'])->toBe(2);
    });
})->with([
    'reply without result' => ['no_result', 'Missing or invalid `result` object'],
    'JSON string reply' => ['scalar', 'Expected a JSON object response'],
    'reply that is not JSON' => ['malformed', 'Malformed JSON response from sidecar'],
]);

it('never retries on a new connection, also for an idempotent call', function (): void {
    withScriptedStub(function (ProcessHelper $stub): void {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $exception = catchSidecarError(fn () => $transport->call('t', 'close', idempotent: true));

        expect($exception->getMessage())->toContain('Sidecar closed the connection before sending a response.')
            ->and($exception->isTransportFailure())->toBeTrue()
            // Connection 1 took the failed call; a retry would have used connection 2.
            ->and($transport->call('t', 'ok')['conn'])->toBe(2);
    });
});

it('opens a new connection for each call when it is not persistent', function (): void {
    withScriptedStub(function (ProcessHelper $stub): void {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, persistent: false);

        expect($transport->call('t', 'ok')['conn'])->toBe(1)
            ->and($transport->__debugInfo()['connected'])->toBeFalse()
            ->and($transport->call('t', 'ok')['conn'])->toBe(2)
            ->and($transport->call('t', 'ok')['conn'])->toBe(3);
    });
});

it('sends sequential ids, an empty payload as an object, and the auth token only when set', function (): void {
    withScriptedStub(function (ProcessHelper $stub): void {
        $withToken = new SidecarTransport(endpoint: $stub->readyEndpoint, authToken: 'tok-123');
        $first = json_decode($withToken->call('acme', 'echo')['raw'], false, 512, JSON_THROW_ON_ERROR);
        $second = json_decode($withToken->call('acme', 'echo', ['a' => 1])['raw'], true, 512, JSON_THROW_ON_ERROR);

        expect($first->id)->toBe('r1')
            ->and($first->payload)->toBeInstanceOf(stdClass::class)
            ->and($first->auth_token)->toBe('tok-123')
            ->and($first->module)->toBe('acme')
            ->and($second['id'])->toBe('r2')
            ->and($second['payload'])->toBe(['a' => 1]);

        // The stub serves one connection at a time.
        $withToken->disconnect();
        $noToken = new SidecarTransport(endpoint: $stub->readyEndpoint, authToken: '');
        $raw = json_decode($noToken->call('acme', 'echo')['raw'], true, 512, JSON_THROW_ON_ERROR);
        expect($raw)->not->toHaveKey('auth_token');
    });
});

it('closes its socket on disconnect and connects again on the next call', function (): void {
    withScriptedStub(function (ProcessHelper $stub): void {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        expect($transport->call('t', 'ok')['conn'])->toBe(1)
            ->and($transport->__debugInfo()['connected'])->toBeTrue();

        $transport->disconnect();
        expect($transport->__debugInfo()['connected'])->toBeFalse()
            ->and($transport->call('t', 'ok')['conn'])->toBe(2)
            ->and($transport->__debugInfo()['sequence'])->toBe(2);
    });
});
