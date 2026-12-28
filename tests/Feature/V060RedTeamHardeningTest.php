<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;

it('P0-2: SidecarTransport enforces bounded 64 KiB write chunk sizing and classifies slow write timeout as timeout', function (): void {
    expect(SidecarTransport::effectiveWriteChunkSize(200_000, 65_536))->toBe(65_536)
        ->and(SidecarTransport::effectiveWriteChunkSize(1_024, 65_536))->toBe(1_024)
        ->and(SidecarTransport::effectiveWriteChunkSize(1, 65_536))->toBe(1);

    // Start a silent TCP listener that accepts a connection and never reads so a large blocking write stalls and times out.
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($server)->not->toBeFalse();
    $address = 'tcp://'.stream_socket_get_name($server, false);

    $accepted = null;
    try {
        $transport = new SidecarTransport(
            endpoint: $address,
            connectTimeoutSeconds: 1.0,
            readTimeoutSeconds: 0.15,
            persistent: true,
        );

        // Send a 3 MiB payload (> kernel TCP send/recv buffers on loopback) while the peer never reads.
        $payload = ['blob' => str_repeat('z', 3 * 1024 * 1024)];
        $started = hrtime(true);

        // Accept on the server side only in a non-blocking tick or let backlog accept it; either way
        // the TCP window fills and fwrite/fgets times out cleanly as SidecarTransportException::timeout().
        try {
            $transport->call('t', 'big', $payload, idempotent: true);
            $this->fail('expected timeout exception');
        } catch (SidecarTransportException $exception) {
            $elapsed = (hrtime(true) - $started) / 1e9;
            expect($exception->isTransportFailure())->toBeTrue()
                ->and($exception->getMessage())->toContain('Timed out after 0.15s')
                ->and($elapsed)->toBeLessThan(1.5)
                ->and($transport->__debugInfo()['connected'])->toBeFalse();
        }
    } finally {
        if (is_resource($accepted)) {
            fclose($accepted);
        }
        fclose($server);
    }
});

it('P0-3: pipelined batch rejection (MALFORMED_JSON / INVALID_REQUEST_ID / 3x UNAUTHORIZED) uses abortedInBatch and never trips circuit breaker', function (): void {
    // 1. Verify SidecarTransportException::abortedInBatch semantics.
    $aborted = SidecarTransportException::abortedInBatch('tcp://127.0.0.1:7878', 'No reply: earlier call rejected');
    expect($aborted->isTransportFailure())->toBeFalse()
        ->and($aborted->isAbortedInBatch())->toBeTrue()
        ->and($aborted->provesSidecarReachable())->toBeFalse();

    // 2. Scripted sidecar: MALFORMED_JSON on item 1 closes socket; downstream item 2 must get abortedInBatch and NOT trip circuit.
    $stub = Endpoints::scripted();
    try {
        $breaker = new CircuitBreakerTransport(
            new SidecarTransport(endpoint: $stub->readyEndpoint),
            failureThreshold: 1,
        );

        $replies = $breaker->callMany([
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'rejected'),
            new SidecarCall('t', 'ok'),
        ]);

        expect($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->error()?->context()['error_code'] ?? null)->toBe('MALFORMED_JSON')
            ->and($replies[1]->error()?->isTransportFailure())->toBeFalse()
            ->and($replies[2]->error()?->isAbortedInBatch())->toBeTrue()
            ->and($replies[2]->error()?->isTransportFailure())->toBeFalse()
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        $stub->stop();
    }

    // 3. INVALID_REQUEST_ID with empty id closes socket and must NOT trip circuit breaker.
    $invServer = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($invServer)->not->toBeFalse();
    $invEndpoint = 'tcp://'.stream_socket_get_name($invServer, false);

    // Inline mini-server via forked/proc PHP helper using stream_socket_pair through PipelinedExchange + SidecarTransport
    // Use php -r subprocess so SidecarTransport connects cleanly over TCP.
    $invProc = \Olgun\RustBridge\Tests\Support\ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $c = @stream_socket_accept($s, 5);
        if ($c) {
            fgets($c);
            fwrite($c, json_encode(['id' => '', 'ok' => false, 'error' => ['code' => 'INVALID_REQUEST_ID', 'message' => 'id too long']]) . "\n");
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);
    fclose($invServer);

    try {
        $breaker = new CircuitBreakerTransport(
            new SidecarTransport(endpoint: $invProc->readyEndpoint),
            failureThreshold: 1,
        );
        $replies = $breaker->callMany([
            new SidecarCall('t', 'first'),
            new SidecarCall('t', 'second'),
        ]);

        expect($replies[0]->error()?->context()['error_code'] ?? null)->toBe('INVALID_REQUEST_ID')
            ->and($replies[0]->error()?->isTransportFailure())->toBeFalse()
            ->and($replies[1]->error()?->isAbortedInBatch())->toBeTrue()
            ->and($replies[1]->error()?->isTransportFailure())->toBeFalse()
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        $invProc->stop();
    }

    // 4. 3x UNAUTHORIZED followed by socket close must abort downstream items without tripping circuit breaker.
    $unauthProc = \Olgun\RustBridge\Tests\Support\ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $c = @stream_socket_accept($s, 5);
        if ($c) {
            for ($i = 0; $i < 3; $i++) {
                $line = fgets($c);
                $req = json_decode((string) $line, true);
                fwrite($c, json_encode(['id' => $req['id'], 'ok' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'bad token']]) . "\n");
            }
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $breaker = new CircuitBreakerTransport(
            new SidecarTransport(endpoint: $unauthProc->readyEndpoint),
            failureThreshold: 1,
        );
        $replies = $breaker->callMany([
            new SidecarCall('t', 'u1'),
            new SidecarCall('t', 'u2'),
            new SidecarCall('t', 'u3'),
            new SidecarCall('t', 'u4'),
            new SidecarCall('t', 'u5'),
        ]);

        expect($replies[0]->error()?->context()['error_code'] ?? null)->toBe('UNAUTHORIZED')
            ->and($replies[2]->error()?->context()['error_code'] ?? null)->toBe('UNAUTHORIZED')
            ->and($replies[3]->error()?->isAbortedInBatch())->toBeTrue()
            ->and($replies[3]->error()?->isTransportFailure())->toBeFalse()
            ->and($replies[4]->error()?->isAbortedInBatch())->toBeTrue()
            ->and($replies[4]->error()?->isTransportFailure())->toBeFalse()
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        $unauthProc->stop();
    }
});

it('P1-5: SidecarTransport drops inherited persistent socket and reconnects when OS PID changes across fork()', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, persistent: true);
        expect($transport->call('t', 'ok')['conn'])->toBe(1);

        // Simulate a POSIX fork() where the child inherited $stream opened by a different parent PID.
        $prop = new ReflectionProperty(SidecarTransport::class, 'streamOwnerPid');
        $prop->setValue($transport, (int) getmypid() + 99_999);

        // Next call must detect the PID mismatch, drop the inherited FD, and open a fresh connection (#2).
        expect($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('P1-6: SidecarTransport enforces maxBatchCalls before sending and PipelinedExchange streams multi-frame writes', function (): void {
    $transport = new SidecarTransport(endpoint: Endpoints::closedTcp(), maxBatchCalls: 3);
    $breaker = new CircuitBreakerTransport($transport, failureThreshold: 1);

    try {
        $breaker->callMany([
            new SidecarCall('t', 'a'),
            new SidecarCall('t', 'b'),
            new SidecarCall('t', 'c'),
            new SidecarCall('t', 'd'),
        ]);
        $this->fail('expected invalidRequest when exceeding maxBatchCalls');
    } catch (SidecarTransportException $exception) {
        expect($exception->isLocalRequestError())->toBeTrue()
            ->and($exception->isTransportFailure())->toBeFalse()
            ->and($exception->getMessage())->toContain('exceeds maximum allowed 3 calls');
    }

    expect($breaker->isOpen())->toBeFalse();

    // Verify PipelinedExchange streams mixed small + > 64 KiB frames cleanly without implode() doubling.
    $stub = Endpoints::scripted();
    try {
        $live = new SidecarTransport(endpoint: $stub->readyEndpoint, maxBatchCalls: 16);
        $replies = $live->callMany([
            new SidecarCall('t', 'echo', ['tag' => 'small-1']),
            new SidecarCall('t', 'echo', ['tag' => 'large', 'pad' => str_repeat('A', 140_000)]),
            new SidecarCall('t', 'echo', ['tag' => 'small-2']),
        ]);

        expect($replies)->toHaveCount(3)
            ->and($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->isOk())->toBeTrue()
            ->and($replies[2]->isOk())->toBeTrue();
        $decodedLarge = json_decode($replies[1]->result()['raw'], true, 512, JSON_THROW_ON_ERROR);
        expect(strlen($decodedLarge['payload']['pad']))->toBe(140_000);
    } finally {
        $stub->stop();
    }
});

it('P1-8: ImageInputValidator rejects non-positive limits, clamps dimensions to MAX_DIMENSION, and validates post-decode bounds', function (): void {
    expect(fn () => new ImageInputValidator(maxInputBytes: 0))
        ->toThrow(InvalidImageInputException::class, 'maxInputBytes')
        ->and(fn () => new ImageInputValidator(maxSourceWidth: 0))
        ->toThrow(InvalidImageInputException::class, 'maxSourceWidth')
        ->and(fn () => new ImageInputValidator(maxSourceHeight: -5))
        ->toThrow(InvalidImageInputException::class, 'maxSourceHeight')
        ->and(fn () => new ImageInputValidator(maxSourcePixels: 0))
        ->toThrow(InvalidImageInputException::class, 'maxSourcePixels')
        ->and(fn () => new ImageInputValidator(maxVariants: 0))
        ->toThrow(InvalidImageInputException::class, 'maxVariants');

    $clamped = new ImageInputValidator(
        maxSourceWidth: ImageVariantGenerator::MAX_DIMENSION + 5_000,
        maxSourceHeight: ImageVariantGenerator::MAX_DIMENSION + 5_000,
    );
    expect($clamped->maxSourceWidth)->toBe(ImageVariantGenerator::MAX_DIMENSION)
        ->and($clamped->maxSourceHeight)->toBe(ImageVariantGenerator::MAX_DIMENSION);

    $validator = new ImageInputValidator(maxSourceWidth: 100, maxSourceHeight: 100, maxSourcePixels: 5_000);
    expect(fn () => $validator->validateDecodedDimensions(101, 10))
        ->toThrow(InvalidImageInputException::class, 'exceed configured limit')
        ->and(fn () => $validator->validateDecodedDimensions(80, 80))
        ->toThrow(InvalidImageInputException::class, 'decompression-bomb limit');
});

it('P2-9: rejects non-finite floats across SidecarTransport, PipelinedExchange, CircuitBreakerTransport, and SidecarEndpointConfig', function (): void {
    foreach ([NAN, INF, -INF] as $bad) {
        expect(fn () => new SidecarTransport('tcp://127.0.0.1:7878', connectTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class, 'finite float')
            ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', readTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class, 'finite float')
            ->and(fn () => new CircuitBreakerTransport(new SidecarTransport('tcp://127.0.0.1:7878'), cooldownSeconds: $bad))
            ->toThrow(InvalidArgumentException::class, 'finite float')
            ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', connectTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class, 'finite float')
            ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', readTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class, 'finite float')
            ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', circuitBreakerCooldownSeconds: $bad))
            ->toThrow(InvalidArgumentException::class, 'finite float');
    }

    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        expect(fn () => PipelinedExchange::run($client, ["f\n"], 1024, NAN))
            ->toThrow(InvalidArgumentException::class, 'finite float');
    } finally {
        fclose($client);
        fclose($server);
    }

    $badClockBreaker = new CircuitBreakerTransport(
        new SidecarTransport('tcp://127.0.0.1:7878'),
        clock: static fn (): float => NAN,
    );
    expect(fn () => $badClockBreaker->call('m', 'a'))
        ->toThrow(InvalidArgumentException::class, 'finite float');
});

it('P2-9: binds SidecarPipelineInterface, preserves circuit breaker state on disconnectAll, and handles Octane sandbox/Task/Tick/WorkerStopping', function (): void {
    // 1. SidecarPipelineInterface resolves to the active transport (and respects circuit breaker toggle).
    expect($this->app->make(SidecarPipelineInterface::class))
        ->toBe($this->app->make(SidecarTransportInterface::class))
        ->toBeInstanceOf(SidecarTransport::class);

    config()->set('rust_bridge.sidecar.circuit_breaker.enabled', true);
    expect($this->app->make(SidecarPipelineInterface::class))
        ->toBeInstanceOf(CircuitBreakerTransport::class);
    config()->set('rust_bridge.sidecar.circuit_breaker.enabled', false);

    // 2. SidecarManager::disconnectAll() disconnects sockets while preserving open CircuitBreakerTransport state.
    /** @var SidecarManager $sidecars */
    $sidecars = $this->app->make(SidecarManager::class);
    $sidecars->register('broken-cb', new SidecarEndpointConfig(
        endpoint: Endpoints::closedTcp(),
        connectTimeoutSeconds: 0.2,
        circuitBreakerEnabled: true,
        circuitBreakerFailureThreshold: 1,
        circuitBreakerCooldownSeconds: 30.0,
    ));

    /** @var CircuitBreakerTransport $cb */
    $cb = $sidecars->connection('broken-cb');
    expect(fn () => $cb->call('m', 'a'))->toThrow(SidecarTransportException::class);
    expect($cb->isOpen())->toBeTrue();

    $sidecars->disconnectAll(includeDefault: false);

    // Same breaker instance stays cached and OPEN after disconnectAll().
    expect($sidecars->connection('broken-cb'))->toBe($cb)
        ->and($cb->isOpen())->toBeTrue();

    // 3. Octane TaskTerminated / TickTerminated / RequestTerminated flush resolved modules (including sandbox).
    /** @var BridgeManager $bridge */
    $bridge = $this->app->make(BridgeManager::class);
    $count = 0;
    $bridge->registerModule(new class($count) implements RustModuleDefinition
    {
        public function __construct(private int &$count) {}

        public function name(): string
        {
            return 'v060-octane-mod';
        }

        public function transport(): string
        {
            return 'custom';
        }

        public function contract(): ?string
        {
            return null;
        }

        public function package(): ?string
        {
            return 'tests';
        }

        public function resolve(\Illuminate\Contracts\Foundation\Application $app, BridgeContext $context): object
        {
            $this->count++;

            return (object) ['n' => $this->count];
        }

        public function diagnose(\Illuminate\Contracts\Foundation\Application $app, BridgeContext $context): ModuleDiagnostic
        {
            return new ModuleDiagnostic($this->name(), $this->transport(), true, 'ok');
        }
    });

    $m1 = $bridge->module('v060-octane-mod');
    event('Laravel\Octane\Events\TaskTerminated', [(object) ['sandbox' => $this->app]]);
    $m2 = $bridge->module('v060-octane-mod');
    expect($m2)->not->toBe($m1);

    event('Laravel\Octane\Events\TickTerminated', [(object) ['sandbox' => $this->app]]);
    $m3 = $bridge->module('v060-octane-mod');
    expect($m3)->not->toBe($m2);

    // 4. Custom SidecarTransportInterface is disconnected on WorkerStopping.
    $disconnected = false;
    $customTransport = new class($disconnected) implements SidecarTransportInterface
    {
        public function __construct(private bool &$disconnected) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return [];
        }

        public function disconnect(): void
        {
            $this->disconnected = true;
        }
    };
    $this->app->instance(SidecarTransportInterface::class, $customTransport);

    event('Laravel\Octane\Events\WorkerStopping');
    expect($disconnected)->toBeTrue();
});

it('P2-10: HttpBatchRequest rejects CR/LF/NUL injection in method, contentType, and headers', function (): void {
    expect(fn () => new HttpBatchRequest('k', 'https://example.com', method: "GET\r\nX: 1"))
        ->toThrow(InvalidArgumentException::class, 'method')
        ->and(fn () => new HttpBatchRequest('k', 'https://example.com', method: "GET\0"))
        ->toThrow(InvalidArgumentException::class, 'method')
        ->and(fn () => new HttpBatchRequest('k', 'https://example.com', contentType: "application/json\r\nX-Injected: 1"))
        ->toThrow(InvalidArgumentException::class, 'contentType')
        ->and(fn () => new HttpBatchRequest('k', 'https://example.com', contentType: "application/json\0"))
        ->toThrow(InvalidArgumentException::class, 'contentType')
        ->and(fn () => new HttpBatchRequest('k', 'https://example.com', headers: ["X-Bad\nName" => 'v']))
        ->toThrow(InvalidArgumentException::class, 'header')
        ->and(fn () => new HttpBatchRequest('k', 'https://example.com', headers: ['X-Good' => "v\r\nInjected: 1"]))
        ->toThrow(InvalidArgumentException::class, 'header');
});
