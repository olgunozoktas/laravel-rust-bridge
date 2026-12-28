<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Facades\Storage;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Jobs\GenerateScreenshotVariantsJob;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

it('H4: local invalidRequest during half-open probe never closes the circuit breaker', function (): void {
    $now = 100.0;
    $inner = new RecordingTransport([
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'refused'),
        SidecarTransportException::invalidRequest('tcp://127.0.0.1:1', 'bad local json'),
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'still down'),
    ]);
    $breaker = new CircuitBreakerTransport(
        $inner,
        failureThreshold: 1,
        cooldownSeconds: 10.0,
        clock: function () use (&$now): float {
            return $now;
        },
    );

    // 1. Trip the circuit open until t=110.0.
    expect(fn () => $breaker->call('mod', 'act'))->toThrow(SidecarTransportException::class);
    expect($breaker->isOpen())->toBeTrue();

    // 2. Cooldown expires -> half-open. A local invalidRequest never contacts the sidecar.
    $now = 110.5;
    try {
        $breaker->call('mod', 'act');
        $this->fail('expected invalidRequest');
    } catch (SidecarTransportException $exception) {
        expect($exception->isTransportFailure())->toBeFalse()
            ->and($exception->isLocalRequestError())->toBeTrue()
            ->and($exception->provesSidecarReachable())->toBeFalse();
    }

    // 3. The next real failure must still be treated as a half-open probe and re-open immediately.
    expect(fn () => $breaker->call('mod', 'act'))->toThrow(SidecarTransportException::class);
    expect($breaker->isOpen())->toBeTrue();
});

it('H4: remote rpcError during half-open probe proves reachability and closes the circuit', function (): void {
    $now = 100.0;
    $inner = new RecordingTransport([
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'refused'),
        SidecarTransportException::rpcError('mod', 'act', 'INVALID_INPUT', 'bad arg'),
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'transient 1'),
    ]);
    $breaker = new CircuitBreakerTransport(
        $inner,
        failureThreshold: 2,
        cooldownSeconds: 10.0,
        clock: function () use (&$now): float {
            return $now;
        },
    );

    // Open with threshold=2 using 2 failures on a fresh breaker.
    $inner2 = new RecordingTransport([
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'refused'),
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'refused'),
        SidecarTransportException::rpcError('mod', 'act', 'INVALID_INPUT', 'sidecar answered'),
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'single failure after close'),
    ]);
    $breaker2 = new CircuitBreakerTransport(
        $inner2,
        failureThreshold: 2,
        cooldownSeconds: 10.0,
        clock: function () use (&$now): float {
            return $now;
        },
    );

    expect(fn () => $breaker2->call('mod', 'act'))->toThrow(SidecarTransportException::class);
    expect(fn () => $breaker2->call('mod', 'act'))->toThrow(SidecarTransportException::class);
    expect($breaker2->isOpen())->toBeTrue();

    // Advance past cooldown -> remote rpcError closes circuit (resets consecutiveFailures to 0).
    $now = 111.0;
    try {
        $breaker2->call('mod', 'act');
        $this->fail('expected rpcError');
    } catch (SidecarTransportException $exception) {
        expect($exception->provesSidecarReachable())->toBeTrue();
    }

    // Because circuit closed and reset count to 0, 1 failure (below threshold 2) does NOT re-open.
    expect(fn () => $breaker2->call('mod', 'act'))->toThrow(SidecarTransportException::class);
    expect($breaker2->isOpen())->toBeFalse();
});

it('M2: SidecarTransport enforces 4 MiB client-side request frame cap without tripping circuit', function (): void {
    $transport = new SidecarTransport(endpoint: Endpoints::closedTcp());
    $breaker = new CircuitBreakerTransport($transport, failureThreshold: 1);

    $hugePayload = ['blob' => str_repeat('a', SidecarTransport::MAX_REQUEST_FRAME_BYTES)];

    try {
        $breaker->call('mod', 'act', $hugePayload);
        $this->fail('expected invalidRequest for > 4 MiB frame');
    } catch (SidecarTransportException $exception) {
        expect($exception->isTransportFailure())->toBeFalse()
            ->and($exception->isLocalRequestError())->toBeTrue()
            ->and($exception->getMessage())->toContain('exceeds maximum allowed');
    }

    expect($breaker->isOpen())->toBeFalse();
});

it('L1 & H3: PipelinedExchange enforces exact maxResponseBytes (including newline) and handles peer disconnect without busy spin', function (): void {
    // Exact boundary test: "{\"id\":\"r1\"}\n" is 12 bytes including "\n".
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        fwrite($server, "{\"id\":\"r1\"}\n");
        $ok = PipelinedExchange::run($client, ["frame\n"], 12, 1.0);
        expect($ok['stop'])->toBeNull()->and($ok['lines'])->toBe(["{\"id\":\"r1\"}\n"]);
    } finally {
        fclose($client);
        fclose($server);
    }

    [$client2, $server2] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        fwrite($server2, "{\"id\":\"r1\"}\n");
        // 11-byte limit must reject a 12-byte line (11 payload bytes + 1 newline byte).
        $tooLarge = PipelinedExchange::run($client2, ["frame\n"], 11, 1.0);
        expect($tooLarge['stop'])->toBe('too_large')->and($tooLarge['lines'])->toBe([]);
    } finally {
        fclose($client2);
        fclose($server2);
    }

    // Peer closed immediately while client has > 64 KiB to write: must terminate promptly without busy-spinning.
    [$client3, $server3] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fclose($server3);
    try {
        $started = hrtime(true);
        $res = PipelinedExchange::run($client3, [str_repeat('x', 200_000)."\n"], 1024, 2.0);
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        expect($res['stop'])->toBe('closed')
            ->and($elapsedMs)->toBeLessThan(500.0);
    } finally {
        fclose($client3);
    }
});

it('H1: SidecarTransport resets persistent socket timeout after multi-chunk response', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(
            endpoint: $stub->readyEndpoint,
            readTimeoutSeconds: 1.5,
            persistent: true,
        );

        // Multi-chunk response (> 64 KiB) enters the chunks > 0 path which shortens stream_set_timeout.
        $first = $transport->call('t', 'huge', ['bytes' => 150_000]);
        expect($first['conn'])->toBe(1);

        // Subsequent call on the SAME persistent connection must inherit full 1.5s read timeout, not leftover ms.
        $second = $transport->call('t', 'ok');
        expect($second['conn'])->toBe(1);
    } finally {
        $stub->stop();
    }
});

it('H5: PHP GD rejects upscaling pixel bombs and tall variants exceeding MAX_DIMENSION before canvas allocation', function (): void {
    $generator = new GdImageVariantGenerator(new ImageInputValidator(maxSourcePixels: 1_000_000));
    $smallSquare = $this->syntheticPng(100, 100);

    // 100x100 -> 2000x2000 = 4,000,000 pixels > 1,000,000 pixel limit.
    expect(fn () => $generator->generateWebpVariants($smallSquare, [2000]))
        ->toThrow(InvalidImageInputException::class, 'exceeding maximum pixel limit');

    // Tall variant exceeding MAX_DIMENSION (16383): 100x1000 scaled to width 2000 -> height 20000 > 16383.
    $tall = $this->syntheticPng(100, 1000);
    expect(fn () => $generator->generateWebpVariants($tall, [2000]))
        ->toThrow(InvalidImageInputException::class, 'exceed maximum height');
});

it('M5: GenerateScreenshotVariantsJob rejects leading slash and oversized source files before reading', function (): void {
    expect(fn () => new GenerateScreenshotVariantsJob('/etc/passwd', 'out'))
        ->toThrow(InvalidImageInputException::class, 'without a leading "/"')
        ->and(fn () => new GenerateScreenshotVariantsJob('captures/a.png', '/tmp/out'))
        ->toThrow(InvalidImageInputException::class, 'without a leading "/"');

    Storage::fake('local');
    Storage::disk('local')->put('captures/big.png', str_repeat('X', 2048));

    $job = new GenerateScreenshotVariantsJob('captures/big.png', 'out', 'local');
    $smallValidator = new ImageInputValidator(maxInputBytes: 1024);

    /** @var ImageVariantGenerator $generator */
    $generator = $this->app->make(ImageVariantGenerator::class);
    /** @var FilesystemFactory $fs */
    $fs = $this->app->make(FilesystemFactory::class);

    expect(fn () => $job->handle($generator, $fs, $smallValidator))
        ->toThrow(InvalidImageInputException::class, 'exceeds maximum allowed limit');
});

it('H10: SidecarManager disconnects on overwrite/disconnectAll and Octane lifecycle hooks flush modules and sockets', function (): void {
    $stub = Endpoints::scripted();
    try {
        /** @var SidecarManager $sidecars */
        $sidecars = $this->app->make(SidecarManager::class);
        $sidecars->register('svc', new SidecarEndpointConfig($stub->readyEndpoint));

        $first = $sidecars->connection('svc');
        expect($first->call('t', 'ok')['conn'])->toBe(1)
            ->and($first->__debugInfo()['connected'])->toBeTrue();

        // Overwriting 'svc' must disconnect the old transport immediately.
        $sidecars->register('svc', new SidecarEndpointConfig($stub->readyEndpoint));
        expect($first->__debugInfo()['connected'])->toBeFalse();

        $second = $sidecars->connection('svc');
        expect($second->call('t', 'ok')['conn'])->toBe(2)
            ->and($second->__debugInfo()['connected'])->toBeTrue();

        // Register a dummy module and resolve it on BridgeManager.
        /** @var BridgeManager $bridge */
        $bridge = $this->app->make(BridgeManager::class);
        $resolves = 0;
        $bridge->registerModule(new class($resolves) implements RustModuleDefinition
        {
            public function __construct(private int &$count) {}

            public function name(): string
            {
                return 'octane-test';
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

        $m1 = $bridge->module('octane-test');
        expect($bridge->module('octane-test'))->toBe($m1);

        // Octane RequestTerminated flushes resolved modules while keeping persistent sidecars connected.
        event('Laravel\Octane\Events\RequestTerminated');
        $m2 = $bridge->module('octane-test');
        expect($m2)->not->toBe($m1)
            ->and($second->__debugInfo()['connected'])->toBeTrue();

        // Octane WorkerStopping disconnects all sidecar sockets and flushes resolved modules.
        event('Laravel\Octane\Events\WorkerStopping');
        expect($second->__debugInfo()['connected'])->toBeFalse();
        expect($bridge->module('octane-test'))->not->toBe($m2);
    } finally {
        $stub->stop();
    }
});
