<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

/**
 * Recursively inspects an exception trace array to ensure `$secret` never appears in any frame argument or string.
 *
 * @param  array<mixed>  $data
 */
function assertTraceRedactsSecret(array $data, string $secret): void
{
    foreach ($data as $key => $value) {
        if (is_string($key)) {
            expect($key)->not->toContain($secret);
        }

        if (is_string($value)) {
            expect($value)->not->toContain($secret);
        } elseif (is_array($value)) {
            assertTraceRedactsSecret($value, $secret);
        } elseif ($value instanceof SensitiveParameterValue) {
            expect(true)->toBeTrue();
        }
    }
}

it('P0-1: marks raw NDJSON frame parameters as #[SensitiveParameter] and never leaks auth_token in exception stack traces', function (): void {
    // 1. Static reflection guarantees SensitiveParameter on every method accepting raw frames with auth_token.
    $exchangeFrameParam = new ReflectionParameter([SidecarTransport::class, 'exchange'], 'frame');
    expect($exchangeFrameParam->getAttributes(SensitiveParameter::class))->not->toBeEmpty();

    $writeSliceParam = new ReflectionParameter([SidecarTransport::class, 'writeSliceWithEintrRetry'], 'slice');
    expect($writeSliceParam->getAttributes(SensitiveParameter::class))->not->toBeEmpty();

    $pipelineFramesParam = new ReflectionParameter([PipelinedExchange::class, 'run'], 'frames');
    expect($pipelineFramesParam->getAttributes(SensitiveParameter::class))->not->toBeEmpty();

    $secret = 'v080-ultra-secret-auth-token-987654321';

    // 2. Runtime stack trace from SidecarTransport::call() -> exchange() timeout/protocol error must redact $frame.
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $c = @stream_socket_accept($s, 5);
        if ($c) {
            // Read request then stall longer than client read timeout so exchange() throws SidecarTransportException.
            fgets($c);
            usleep(600_000);
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(
            endpoint: $proc->readyEndpoint,
            readTimeoutSeconds: 0.08,
            authToken: $secret,
        );

        $caught = null;
        try {
            $transport->call('system', 'health');
        } catch (SidecarTransportException $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(SidecarTransportException::class)
            ->and($caught->getMessage())->not->toContain($secret)
            ->and($caught->getTraceAsString())->not->toContain($secret);
        assertTraceRedactsSecret($caught->getTrace(), $secret);
    } finally {
        $proc->stop();
    }

    // 3. Runtime stack trace from PipelinedExchange::run() must redact $frames containing auth_token.
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    [$client, $server] = $pair;
    try {
        $caughtPipeline = null;
        try {
            PipelinedExchange::run(
                $client,
                [json_encode(['id' => 'r1', 'auth_token' => $secret, 'module' => 'm', 'action' => 'a'], JSON_THROW_ON_ERROR)."\n"],
                1024,
                -1.0, // triggers InvalidArgumentException inside PipelinedExchange::run() with $frames on the stack
            );
        } catch (InvalidArgumentException $e) {
            $caughtPipeline = $e;
        }

        expect($caughtPipeline)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($caughtPipeline->getTraceAsString())->not->toContain($secret);
        assertTraceRedactsSecret($caughtPipeline->getTrace(), $secret);
    } finally {
        fclose($client);
        fclose($server);
    }
});

it('P1-1: probes half-closed idle sockets with stream_select(0,0) so non-idempotent POST RPCs reconnect cleanly without tripping CircuitBreaker', function (): void {
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        for ($conn = 1; $conn <= 2; $conn++) {
            $c = @stream_socket_accept($s, 5);
            if (! $c) {
                break;
            }
            $line = fgets($c);
            $req = json_decode((string) $line, true);
            fwrite($c, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['conn' => $conn]]) . "\n");
            fflush($c);
            if ($conn === 1) {
                // Close after client has read reply #1 (simulating sidecar idle_timeout sending FIN while PHP is idle).
                usleep(30_000);
            }
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 2.0);
        $breaker = new CircuitBreakerTransport($transport, failureThreshold: 1, cooldownSeconds: 10.0);

        // Call 1 opens connection #1 and succeeds; 30ms later server sends FIN while PHP sits idle.
        expect($breaker->call('orders', 'create', ['n' => 1], idempotent: false))->toBe(['conn' => 1]);

        // Wait for the server's idle FIN to arrive; PHP's cached meta['eof'] is STILL false because PHP hasn't read!
        usleep(70_000);
        $streamProp = (new ReflectionProperty(SidecarTransport::class, 'stream'))->getValue($transport);
        expect(is_resource($streamProp))->toBeTrue()
            ->and(stream_get_meta_data($streamProp)['eof'])->toBeFalse();

        // Call 2 is a non-idempotent POST RPC (idempotent: false). Readiness probe detects half-closed FIN,
        // disconnects, opens fresh connection #2 ($reused = false), succeeds, and keeps CircuitBreaker CLOSED!
        expect($breaker->call('orders', 'create', ['n' => 2], idempotent: false))->toBe(['conn' => 2])
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        $proc->stop();
    }
});

it('P1-1: detects trailing unsolicited bytes on an idle persistent stream and reconnects cleanly', function (): void {
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        for ($conn = 1; $conn <= 2; $conn++) {
            $c = @stream_socket_accept($s, 5);
            if (! $c) {
                break;
            }
            $line = fgets($c);
            $req = json_decode((string) $line, true);
            fwrite($c, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['conn' => $conn]]) . "\n");
            if ($conn === 1) {
                // Inject unsolicited trailing garbage after reply #1 while keeping socket open.
                fwrite($c, "unsolicited-garbage\n");
            }
            fflush($c);
            usleep(200_000);
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 2.0);
        expect($transport->call('m', 'a'))->toBe(['conn' => 1]);
        usleep(40_000);

        // Next call detects unread_bytes > 0 / stream_select readability and reconnects cleanly on connection #2.
        expect($transport->call('m', 'b'))->toBe(['conn' => 2]);
    } finally {
        $proc->stop();
    }
});

it('P1-4: preserves error_get_last() in exchange() and validates AnTT write-coalescing bounds', function (): void {
    expect(PipelinedExchange::remainingCoalesceBytes(0, 65_536))->toBe(65_536)
        ->and(PipelinedExchange::remainingCoalesceBytes(65_536, 65_536))->toBe(0)
        ->and(PipelinedExchange::remainingCoalesceBytes(100, 1024))->toBe(924)
        ->and(PipelinedExchange::coalescedWriteLength(100, 200, 1024))->toBe(300)
        ->and(PipelinedExchange::coalescedWriteLength(900, 200, 1024))->toBe(900);

    @trigger_error('v080-preexisting-notice', E_USER_NOTICE);
    expect(error_get_last()['message'] ?? null)->toBe('v080-preexisting-notice');

    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $c = @stream_socket_accept($s, 5);
        if ($c) {
            $line = fgets($c);
            $req = json_decode((string) $line, true);
            fwrite($c, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['ok' => true]]) . "\n");
            fflush($c);
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 2.0);
        expect($transport->call('m', 'ok'))->toBe(['ok' => true]);
        expect(error_get_last()['message'] ?? null)->toBe('v080-preexisting-notice');
    } finally {
        $proc->stop();
    }
});

it('P2-1 & P2-2: threads sandbox Application into SidecarManager::connection(), rejects trimmed default name, and normalizes whitespace-only authToken', function (): void {
    // 1. SidecarManager::register() rejects whitespace-padded "default".
    $manager = app(SidecarManager::class);
    $cfg = new SidecarEndpointConfig('tcp://127.0.0.1:7879');
    foreach ([' default', 'default ', " \tdefault\n "] as $badName) {
        expect(fn () => $manager->register($badName, $cfg))
            ->toThrow(InvalidArgumentException::class, 'default');
    }

    // 2. Consistent whitespace-only authToken rejection & trimming in SidecarEndpointConfig and SidecarTransport.
    $blankCfg = new SidecarEndpointConfig('tcp://127.0.0.1:7878', authToken: "  \t\n  ");
    expect($blankCfg->authToken)->toBeNull()
        ->and($blankCfg->hasAuthToken())->toBeFalse()
        ->and($blankCfg->__debugInfo()['authToken'])->toBeNull();

    $trimmedCfg = new SidecarEndpointConfig('tcp://127.0.0.1:7878', authToken: '  my-secret  ');
    expect($trimmedCfg->authToken)->toBe('my-secret')
        ->and($trimmedCfg->hasAuthToken())->toBeTrue()
        ->and($trimmedCfg->__debugInfo()['authToken'])->toBe('[REDACTED]');

    $blankTransport = new SidecarTransport('tcp://127.0.0.1:7878', authToken: "   \t  ");
    expect($blankTransport->__debugInfo()['authToken'])->toBeNull();

    // 3. Octane sandbox container isolation: SidecarModuleDefinition resolves SidecarTransportInterface from $sandbox!
    $rootTransport = new RecordingTransport(['source' => 'root']);
    $sandboxTransport = new RecordingTransport(['source' => 'sandbox']);

    app()->instance(SidecarTransportInterface::class, $rootTransport);

    $sandbox = clone app();
    $sandbox->instance(SidecarTransportInterface::class, $sandboxTransport);

    $bridge = app(BridgeManager::class);
    $bridge->registerSidecarModule(new SidecarModuleDefinition(
        name: 'v080_sandbox_mod',
        factory: static fn (Application $app, SidecarTransportInterface $transport): object => new class($transport)
        {
            public function __construct(public SidecarTransportInterface $transport) {}
        },
        sidecarConnection: 'default',
    ));

    $rootResolved = $bridge->module('v080_sandbox_mod');
    $sandboxResolved = $bridge->module('v080_sandbox_mod', $sandbox);

    expect($rootResolved->transport)->toBe($rootTransport)
        ->and($sandboxResolved->transport)->toBe($sandboxTransport);
});
