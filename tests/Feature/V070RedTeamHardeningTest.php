<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;
use Olgun\RustBridge\Tests\Support\ProcessHelper;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

it('P0-4: tracks consecutive UNAUTHORIZED across calls, disconnects at 3, and classifies remaining batch calls as abortedInBatch', function (): void {
    // Server mimics Rust sidecar: closes socket after 3 consecutive UNAUTHORIZED frames across a connection.
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        for ($conn = 0; $conn < 2; $conn++) {
            $c = @stream_socket_accept($s, 5);
            if (! $c) {
                break;
            }
            $unauth = 0;
            while (($line = fgets($c)) !== false) {
                $req = json_decode($line, true);
                if (! is_array($req)) {
                    break;
                }
                if (($req['action'] ?? '') === 'unauth') {
                    $unauth++;
                    fwrite($c, json_encode(['id' => $req['id'], 'ok' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'bad token']]) . "\n");
                    fflush($c);
                    if ($unauth >= 3) {
                        break;
                    }
                } else {
                    $unauth = 0;
                    fwrite($c, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['conn' => $conn + 1]]) . "\n");
                    fflush($c);
                }
            }
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 2.0);
        $breaker = new CircuitBreakerTransport($transport, failureThreshold: 1, cooldownSeconds: 10.0);

        // 2 sequential UNAUTHORIZED calls keep the socket open (count = 2 on both client & server).
        for ($i = 0; $i < 2; $i++) {
            expect(fn () => $breaker->call('m', 'unauth'))->toThrow(SidecarTransportException::class);
            expect($transport->__debugInfo()['connected'])->toBeTrue();
        }

        // Now a pipelined batch starts with a 3rd UNAUTHORIZED: server closes socket, client immediately disconnects,
        // remaining batch calls get abortedInBatch (NOT transport failures), and CircuitBreaker stays CLOSED!
        $replies = $breaker->callMany([
            new SidecarCall('m', 'unauth'),
            new SidecarCall('m', 'ok'),
            new SidecarCall('m', 'ok'),
        ]);

        expect($replies)->toHaveCount(3)
            ->and($replies[0]->error()?->context()['error_code'] ?? null)->toBe('UNAUTHORIZED')
            ->and($replies[0]->error()?->isTransportFailure())->toBeFalse()
            ->and($replies[1]->error()?->isAbortedInBatch())->toBeTrue()
            ->and($replies[1]->error()?->isTransportFailure())->toBeFalse()
            ->and($replies[2]->error()?->isAbortedInBatch())->toBeTrue()
            ->and($replies[2]->error()?->isTransportFailure())->toBeFalse()
            ->and($transport->__debugInfo()['connected'])->toBeFalse()
            ->and($breaker->isOpen())->toBeFalse();

        // Next call opens fresh connection #2 cleanly without tripping on a stale cached socket.
        expect($breaker->call('m', 'ok'))->toBe(['conn' => 2]);
    } finally {
        $proc->stop();
    }
});

it('P0-4: disconnects immediately after 3 sequential call() UNAUTHORIZED replies and resets counter on non-UNAUTHORIZED reply', function (): void {
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $c = @stream_socket_accept($s, 5);
        if ($c) {
            while (($line = fgets($c)) !== false) {
                $req = json_decode($line, true);
                if (! is_array($req)) {
                    break;
                }
                if (($req['action'] ?? '') === 'unauth') {
                    fwrite($c, json_encode(['id' => $req['id'], 'ok' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'bad']]) . "\n");
                } elseif (($req['action'] ?? '') === 'other_err') {
                    fwrite($c, json_encode(['id' => $req['id'], 'ok' => false, 'error' => ['code' => 'INVALID_INPUT', 'message' => 'bad arg']]) . "\n");
                }
                fflush($c);
            }
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 2.0);

        // 2 UNAUTHORIZED + 1 other RPC error resets counter back to 0 -> stays connected.
        expect(fn () => $transport->call('m', 'unauth'))->toThrow(SidecarTransportException::class);
        expect(fn () => $transport->call('m', 'unauth'))->toThrow(SidecarTransportException::class);
        expect(fn () => $transport->call('m', 'other_err'))->toThrow(SidecarTransportException::class);
        expect($transport->__debugInfo()['connected'])->toBeTrue();

        // Now 3 consecutive UNAUTHORIZED -> client disconnects immediately on the 3rd.
        expect(fn () => $transport->call('m', 'unauth'))->toThrow(SidecarTransportException::class);
        expect($transport->__debugInfo()['connected'])->toBeTrue();
        expect(fn () => $transport->call('m', 'unauth'))->toThrow(SidecarTransportException::class);
        expect($transport->__debugInfo()['connected'])->toBeTrue();
        expect(fn () => $transport->call('m', 'unauth'))->toThrow(SidecarTransportException::class);
        expect($transport->__debugInfo()['connected'])->toBeFalse();
    } finally {
        $proc->stop();
    }
});

it('P0-5: rejects <= 0.0 and > 86400.0 timeouts/cooldowns, maxBatchCalls < 1, and maxResponseBytes < 512', function (): void {
    expect(PipelinedExchange::timeoutBudgetNs(1))->toBe(1_000_000)
        ->and(PipelinedExchange::timeoutBudgetNs(86_400_000))->toBe(86_400_000_000_000);

    foreach ([0.0, -0.001, -10.0, 86_400.1, 1e300, INF, -INF, NAN] as $bad) {
        expect(fn () => new SidecarTransport('tcp://127.0.0.1:7878', connectTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', readTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => new CircuitBreakerTransport(new SidecarTransport('tcp://127.0.0.1:7878'), cooldownSeconds: $bad))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', connectTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', readTimeoutSeconds: $bad))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', circuitBreakerCooldownSeconds: $bad))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxBatchCalls: 0))
        ->toThrow(InvalidArgumentException::class, 'maxBatchCalls')
        ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxResponseBytes: 511))
        ->toThrow(InvalidArgumentException::class, 'maxResponseBytes')
        ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxBatchResponseBytes: 511))
        ->toThrow(InvalidArgumentException::class, 'maxBatchResponseBytes')
        ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', maxBatchCalls: 0))
        ->toThrow(InvalidArgumentException::class, 'maxBatchCalls')
        ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', maxResponseBytes: 511))
        ->toThrow(InvalidArgumentException::class, 'maxResponseBytes');

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    [$client, $server] = $pair;
    try {
        foreach ([0.0, -1.0, 86_400.5, 1e300, INF, NAN] as $bad) {
            expect(fn () => PipelinedExchange::run($client, ["f\n"], 1024, $bad))
                ->toThrow(InvalidArgumentException::class);
        }
        expect(fn () => PipelinedExchange::run($client, ["f\n"], 1024, 1.0, 0))
            ->toThrow(InvalidArgumentException::class, 'maxBatchResponseBytes');
    } finally {
        fclose($client);
        fclose($server);
    }
});

it('P1-7: PipelinedExchange detects EINTR across locales/errno tokens and preserves error_get_last()', function (): void {
    expect(PipelinedExchange::isInterruptedSystemCall('stream_select(): Unable to select [4]: Interrupted system call'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('stream_select(): Unable to select [4]: Sistem çağrısı kesildi'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('stream_select failed with EINTR'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('stream_select(): Unable to select [32]: Broken pipe'))->toBeFalse()
        ->and(PipelinedExchange::isInterruptedSystemCall(null))->toBeFalse()
        ->and(PipelinedExchange::isInterruptedSystemCall(''))->toBeFalse();

    // Verify PipelinedExchange::run() does NOT clobber the application's pre-existing error_get_last().
    @trigger_error('v070-preexisting-notice', E_USER_NOTICE);
    $before = error_get_last();
    expect($before['message'] ?? null)->toBe('v070-preexisting-notice');

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    [$client, $server] = $pair;
    try {
        fwrite($server, "{\"id\":\"r1\",\"ok\":true,\"result\":{}}\n");
        $res = PipelinedExchange::run($client, ["{\"id\":\"r1\"}\n"], 1024, 1.0);
        expect($res['clean'])->toBeTrue();
        expect(error_get_last()['message'] ?? null)->toBe('v070-preexisting-notice');
    } finally {
        fclose($client);
        fclose($server);
    }
});

it('P1-12: SidecarTransport never double-retries a fresh socket opened after feof() reconnect', function (): void {
    $countFile = sys_get_temp_dir().'/lrb-v070-conns-'.uniqid('', true).'.txt';
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        sprintf(<<<'PHP'
        $countFile = %s;
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $conns = 0;
        for ($i = 0; $i < 3; $i++) {
            $c = @stream_socket_accept($s, 1);
            if (! $c) {
                break;
            }
            $conns++;
            file_put_contents($countFile, (string) $conns);
            if ($conns === 1) {
                $line = fgets($c);
                $req = json_decode((string) $line, true);
                fwrite($c, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['ok' => true]]) . "\n");
                fflush($c);
            } else {
                // Fresh connection #2 (and any accidental retry #3): read request then close without replying.
                fgets($c);
            }
            fclose($c);
        }
        fclose($s);
        PHP, var_export($countFile, true)),
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 1.0);

        // Call 1 succeeds on connection #1, then server closes connection #1.
        expect($transport->call('m', 'ok', idempotent: true))->toBe(['ok' => true]);

        // Wait briefly and read/peek so PHP's stream sees EOF on connection #1 (simulating feof() === true).
        usleep(50_000);
        $ref = new ReflectionProperty($transport, 'stream');
        $stream = $ref->getValue($transport);
        @fread($stream, 1); // triggers feof($stream) === true on the closed peer socket
        expect(feof($stream))->toBeTrue();

        // Call 2 (idempotent: true): connect() detects feof(), opens FRESH connection #2 ($reused === false).
        // Server closes fresh connection #2 without replying -> MUST NOT retry on connection #3!
        expect(fn () => $transport->call('m', 'fail', idempotent: true))
            ->toThrow(SidecarTransportException::class, 'closed the connection');

        usleep(50_000);
        expect((int) file_get_contents($countFile))->toBe(2);
    } finally {
        $proc->stop();
        @unlink($countFile);
    }
});

it('P1-13: guards shutdown with isShared(), disconnects shared SidecarPipelineInterface, fixes dot-name sidecar lookup, and threads sandbox Application through BridgeManager::module()', function (): void {
    // 1. Non-shared bind() factory MUST NOT be re-instantiated on WorkerStopping or disconnectAll().
    $factoryCalls = 0;
    $this->app->bind(SidecarTransportInterface::class, function () use (&$factoryCalls): SidecarTransportInterface {
        $factoryCalls++;

        return new RecordingTransport([]);
    });
    $this->app->make(SidecarTransportInterface::class);
    expect($factoryCalls)->toBe(1);

    // Register a shared SidecarPipelineInterface instance that MUST be disconnected on WorkerStopping.
    $pipelineDisconnected = false;
    $sharedPipeline = new class($pipelineDisconnected) implements SidecarPipelineInterface
    {
        public function __construct(private bool &$disconnected) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return [];
        }

        public function callMany(array $calls, bool $idempotent = false): array
        {
            return [];
        }

        public function disconnect(): void
        {
            $this->disconnected = true;
        }
    };
    $this->app->instance(SidecarPipelineInterface::class, $sharedPipeline);

    event('Laravel\Octane\Events\WorkerStopping');
    expect($factoryCalls)->toBe(1) // non-shared binding was NOT instantiated again!
        ->and($pipelineDisconnected)->toBeTrue();

    // 2. Dot-name sidecar lookup in config/rust_bridge.php works when key contains a dot.
    config()->set('rust_bridge.sidecars', [
        'acme.http' => [
            'endpoint' => 'tcp://127.0.0.1:7899',
            'max_batch_response_bytes' => 8192,
        ],
    ]);
    /** @var SidecarManager $sidecars */
    $sidecars = $this->app->make(SidecarManager::class);
    $dotTransport = $sidecars->connection('acme.http');
    expect($dotTransport)->toBeInstanceOf(SidecarTransport::class)
        ->and($dotTransport->__debugInfo()['endpoint'])->toBe('tcp://127.0.0.1:7899')
        ->and($dotTransport->__debugInfo()['maxBatchResponseBytes'])->toBe(8192);

    // 3. BridgeManager::module() threads resolving ?Application $app (e.g. Octane sandbox) without polluting root cache.
    /** @var BridgeManager $bridge */
    $bridge = $this->app->make(BridgeManager::class);
    $seenApps = [];
    $bridge->registerModule(new class($seenApps) implements RustModuleDefinition
    {
        /** @param list<Application> $seenApps */
        public function __construct(private array &$seenApps) {}

        public function name(): string
        {
            return 'v070-sandbox-mod';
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

        public function resolve(Application $app, BridgeContext $context): object
        {
            $this->seenApps[] = $app;

            return (object) ['app_id' => spl_object_id($app)];
        }

        public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
        {
            return new ModuleDiagnostic($this->name(), $this->transport(), true, 'ok');
        }
    });

    $rootObj = $bridge->module('v070-sandbox-mod');
    $sandbox = clone $this->app;
    $sandboxObj = $bridge->module('v070-sandbox-mod', $sandbox);

    expect($rootObj->app_id)->toBe(spl_object_id($this->app))
        ->and($sandboxObj->app_id)->toBe(spl_object_id($sandbox))
        ->and($bridge->module('v070-sandbox-mod'))->toBe($rootObj)
        ->and($seenApps)->toHaveCount(2);
});

it('P1-14 & P2-17: ImageInputValidator asserts is_int($width), clamps maxSourcePixels <= MAX_DIMENSION^2, and GdImageVariantGenerator keeps ob_get_level clean', function (): void {
    $validator = new ImageInputValidator(maxSourcePixels: PHP_INT_MAX);
    expect($validator->maxSourcePixels)->toBe(ImageVariantGenerator::MAX_DIMENSION * ImageVariantGenerator::MAX_DIMENSION);

    foreach ([['768'], [768.5], [null], [true]] as $badWidths) {
        expect(fn () => $validator->validateParameters('bytes', $badWidths, 80, 4))
            ->toThrow(InvalidImageInputException::class, 'Target width must be an integer');
    }

    if (extension_loaded('gd') && function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false) === true) {
        $img = imagecreatetruecolor(32, 24);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        unset($img);

        $levelBefore = ob_get_level();
        $batch = (new GdImageVariantGenerator)->generateWebpVariants($png, [16], 80);
        expect(ob_get_level())->toBe($levelBefore)
            ->and($batch->variants)->toHaveKey(16);
    }
});

it('P2-16: PipelinedExchange and SidecarTransport enforce maxBatchResponseBytes aggregate cap', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    [$client, $server] = $pair;
    try {
        // 3 lines of 400 bytes each (1,200 total): each line < maxLineBytes (600), but total > maxBatchResponseBytes (900).
        $line = str_repeat('a', 399)."\n";
        fwrite($server, $line.$line.$line);
        $res = PipelinedExchange::run($client, ["1\n", "2\n", "3\n"], 600, 1.0, 900);
        expect($res['stop'])->toBe('batch_too_large')
            ->and($res['clean'])->toBeFalse()
            ->and($res['lines'])->toHaveCount(2);
    } finally {
        fclose($client);
        fclose($server);
    }

    $cfg = SidecarEndpointConfig::fromArray([
        'endpoint' => 'tcp://127.0.0.1:7878',
        'max_batch_response_bytes' => 16_384,
    ]);
    expect($cfg->maxBatchResponseBytes)->toBe(16_384)
        ->and($cfg->__debugInfo()['maxBatchResponseBytes'])->toBe(16_384);
});

it('P2-18: CircuitBreakerTransport unifies CLOSED-state reset on provesSidecarReachable() across call() and callMany()', function (): void {
    // 2 transport failures + 1 reachable remote rpcError resets consecutiveFailures to 0 in CLOSED state ->
    // 2 more transport failures still do NOT open a threshold-3 circuit!
    $inner = new RecordingTransport([
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
        SidecarTransportException::rpcError('m', 'a', 'INVALID_INPUT', 'bad arg'),
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
    ]);
    $breaker = new CircuitBreakerTransport($inner, failureThreshold: 3, cooldownSeconds: 10.0);

    for ($i = 0; $i < 5; $i++) {
        try {
            $breaker->call('m', 'a');
        } catch (SidecarTransportException) {
        }
    }
    expect($breaker->isOpen())->toBeFalse();

    // Conversely, a local invalidRequest does NOT prove sidecar reachable -> does NOT reset consecutiveFailures!
    $inner2 = new RecordingTransport([
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
        SidecarTransportException::invalidRequest('tcp://h:1', 'bad json'),
        SidecarTransportException::connectionFailed('tcp://h:1', 'refused'),
    ]);
    $breaker2 = new CircuitBreakerTransport($inner2, failureThreshold: 3, cooldownSeconds: 10.0);

    for ($i = 0; $i < 4; $i++) {
        try {
            $breaker2->call('m', 'a');
        } catch (SidecarTransportException) {
        }
    }
    expect($breaker2->isOpen())->toBeTrue();
});

it('P3-20: SidecarTransport keeps $timeoutDirty clean on common fast path and restores it after multi-chunk reads', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, readTimeoutSeconds: 2.0);
        $dirtyProp = new ReflectionProperty($transport, 'timeoutDirty');

        // Common fast RPCs keep $timeoutDirty === false (0 setsockopt syscalls per call).
        expect($transport->call('t', 'ok'))->toBeArray()
            ->and($dirtyProp->getValue($transport))->toBeFalse();
        expect($transport->call('t', 'ok'))->toBeArray()
            ->and($dirtyProp->getValue($transport))->toBeFalse();

        // Large multi-chunk reply (> 64 KiB) shortens timeout mid-read and restores $timeoutDirty back to false in finally.
        $big = $transport->call('t', 'huge', ['bytes' => 150_000]);
        expect(strlen((string) ($big['pad'] ?? '')))->toBe(150_000)
            ->and($dirtyProp->getValue($transport))->toBeFalse();
    } finally {
        $stub->stop();
    }
});
