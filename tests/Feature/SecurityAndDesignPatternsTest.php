<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Data\ImageVariantBatch;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\Jobs\GenerateScreenshotVariantsJob;
use Olgun\RustBridge\Examples\ImageVariants\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelRustHttpClient;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

it('blocks image decompression bombs before decoding pixels', function (): void {
    $validator = new ImageInputValidator(
        maxInputBytes: 10 * 1024 * 1024,
        maxSourceWidth: 16384,
        maxSourceHeight: 16384,
        maxSourcePixels: 50_000,
        maxVariants: 16,
    );
    $gd = new GdImageVariantGenerator($validator);

    // 400x200 = 80,000 pixels > 50,000 pixel limit.
    expect(fn () => $gd->generateWebpVariants($this->syntheticPng(400, 200), [200]))
        ->toThrow(InvalidImageInputException::class, 'decompression-bomb limit');

    $byteLimited = new GdImageVariantGenerator(new ImageInputValidator(maxInputBytes: 32));
    expect(fn () => $byteLimited->generateWebpVariants($this->syntheticPng(64, 64), [32]))
        ->toThrow(InvalidImageInputException::class, 'exceeds maximum allowed limit');

    // When the native Rust extension is loaded, custom configured limits are forwarded to Rust too.
    $detector = NativeExtensionDetector::fromSpec(ImageVariantsServiceProvider::extensionSpec());
    if ($detector->inspect()->compatible) {
        $native = new NativeImageVariantGenerator($detector, $validator);
        expect(fn () => $native->generateWebpVariants($this->syntheticPng(400, 200), [200]))
            ->toThrow(InvalidImageInputException::class, 'decompression-bomb limit');
    }
});

it('redacts auth tokens in SidecarTransport debug output', function (): void {
    $transport = new SidecarTransport(
        endpoint: 'tcp://127.0.0.1:7878',
        authToken: 'super-secret-sidecar-token',
    );

    $debug = $transport->__debugInfo();
    expect($debug['authToken'])->toBe('[REDACTED]')
        ->and(json_encode($debug))->not->toContain('super-secret-sidecar-token');
});

it('rejects path traversal and invalid characters in GenerateScreenshotVariantsJob', function (): void {
    expect(fn () => new GenerateScreenshotVariantsJob('../secrets.png', 'out'))
        ->toThrow(InvalidImageInputException::class, 'parent directory traversal')
        ->and(fn () => new GenerateScreenshotVariantsJob('captures/a.png', 'out/../escape'))
        ->toThrow(InvalidImageInputException::class, 'parent directory traversal')
        ->and(fn () => new GenerateScreenshotVariantsJob("captures/a\0.png", 'out'))
        ->toThrow(InvalidImageInputException::class, 'invalid path characters')
        ->and(fn () => new GenerateScreenshotVariantsJob('captures\\a.png', 'out'))
        ->toThrow(InvalidImageInputException::class, 'invalid path characters');
});

it('rejects non-http schemes and header CRLF injection in LaravelRustHttpClient', function (): void {
    $stubTransport = new class implements SidecarTransportInterface
    {
        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return [];
        }

        public function disconnect(): void {}
    };

    $client = new LaravelRustHttpClient($stubTransport);

    expect(fn () => $client->sendBatch([
        HttpBatchRequest::get('file', 'file:///etc/passwd'),
    ]))->toThrow(InvalidArgumentException::class, 'must use http or https scheme')
        ->and(fn () => $client->sendBatch([
            HttpBatchRequest::get('crlf', 'https://example.com/a', ['x-test' => "ok\r\nX-Evil: 1"]),
        ]))->toThrow(InvalidArgumentException::class, 'invalid control characters');
});

it('opens CircuitBreakerTransport on transport failures without tripping on RPC errors and recovers after cooldown', function (): void {
    $now = 100.0;
    $mode = 'transport_fail';
    $calls = 0;

    $inner = new class($mode, $calls) implements SidecarTransportInterface
    {
        public function __construct(
            public string &$mode,
            public int &$calls,
        ) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            $this->calls++;

            return match ($this->mode) {
                'rpc_error' => throw SidecarTransportException::rpcError($module, $action, 'INVALID_INPUT', 'bad arg'),
                'transport_fail' => throw SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', 'refused'),
                default => ['status' => 'ok'],
            };
        }

        public function disconnect(): void {}
    };

    $breaker = new CircuitBreakerTransport(
        inner: $inner,
        failureThreshold: 2,
        cooldownSeconds: 10.0,
        clock: static function () use (&$now): float {
            return $now;
        },
    );

    // Application-level RPC errors must NOT open the circuit.
    $mode = 'rpc_error';
    expect(fn () => $breaker->call('laravel-http', 'send_batch'))->toThrow(SidecarTransportException::class, 'INVALID_INPUT')
        ->and(fn () => $breaker->call('laravel-http', 'send_batch'))->toThrow(SidecarTransportException::class, 'INVALID_INPUT')
        ->and($breaker->isOpen())->toBeFalse();

    // Two consecutive transport failures open the circuit.
    $mode = 'transport_fail';
    expect(fn () => $breaker->call('system', 'health'))->toThrow(SidecarTransportException::class, 'Could not connect')
        ->and(fn () => $breaker->call('system', 'health'))->toThrow(SidecarTransportException::class, 'Could not connect')
        ->and($breaker->isOpen())->toBeTrue();

    // While open, calls fail fast without hitting the inner transport.
    $callsBeforeFastFail = $calls;
    expect(fn () => $breaker->call('system', 'health'))->toThrow(SidecarTransportException::class, 'circuit breaker is open')
        ->and($calls)->toBe($callsBeforeFastFail);

    // After cooldown expires, a successful probe closes the circuit again.
    $now = 111.0;
    $mode = 'ok';
    expect($breaker->call('system', 'health'))->toBe(['status' => 'ok'])
        ->and($breaker->isOpen())->toBeFalse();
});

it('keeps BridgeManager core free of domain modules until a package registers them', function (): void {
    $pureBridge = new BridgeManager($this->app);

    expect($pureBridge->registeredModules())->toBe([])
        ->and($pureBridge->hasModule('image-variants'))->toBeFalse()
        ->and($pureBridge->hasModule('laravel-http'))->toBeFalse()
        ->and($pureBridge->hasModule('async-fanout'))->toBeFalse();
});

it('dispatches NativeFallbackTriggered event once and supports overriding registered modules via RustBridge', function (): void {
    Event::fake([NativeFallbackTriggered::class]);

    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => false,
        ),
    );
    config()->set('rust_bridge.native.backend', 'auto');

    /** @var ImageVariantGenerator $resolved */
    $resolved = RustBridge::module('image-variants');
    expect($resolved->backendName())->toBe('php-gd');
    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 1);

    // Second resolution in same process does not spam fallback events.
    RustBridge::module('image-variants');
    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 1);

    // Custom native module registration replaces a contract cleanly via Open/Closed polymorphism.
    RustBridge::registerNativeModule(new NativeModuleDefinition(
        name: 'image-variants',
        extension: ImageVariantsServiceProvider::extensionSpec(),
        nativeFactory: fn (): object => new class implements ImageVariantGenerator
        {
            public function generateWebpVariants(
                string $imageBytes,
                array $widths = self::DEFAULT_WIDTHS,
                int $quality = self::DEFAULT_QUALITY,
                int $effort = self::DEFAULT_EFFORT,
            ): ImageVariantBatch {
                return new ImageVariantBatch(1, 1, [], 'custom-stub');
            }

            public function backendName(): string
            {
                return 'custom-stub';
            }
        },
        fallbackFactory: fn (): object => new class implements ImageVariantGenerator
        {
            public function generateWebpVariants(
                string $imageBytes,
                array $widths = self::DEFAULT_WIDTHS,
                int $quality = self::DEFAULT_QUALITY,
                int $effort = self::DEFAULT_EFFORT,
            ): ImageVariantBatch {
                return new ImageVariantBatch(1, 1, [], 'custom-stub');
            }

            public function backendName(): string
            {
                return 'custom-stub';
            }
        },
        contract: ImageVariantGenerator::class,
    ));

    expect($this->app->make(ImageVariantGenerator::class)->backendName())->toBe('custom-stub');
});

it('runs rust-bridge:status Artisan command cleanly', function (): void {
    $this->artisan('rust-bridge:status', ['--no-probe' => true])
        ->expectsOutputToContain('PHP runtime')
        ->expectsOutputToContain('Default native mode')
        ->expectsOutputToContain('Registered Rust modules')
        ->expectsOutputToContain('image-variants')
        ->expectsOutputToContain('laravel-http')
        ->expectsOutputToContain('async-fanout')
        ->assertSuccessful();
});

it('enforces constant-time sidecar auth token and SSRF private-network blocking end-to-end', function (): void {
    $root = dirname(__DIR__, 2);
    $sidecarBinary = $root.'/target/release/laravel-rust-http-sidecar';

    if (! is_file($sidecarBinary)) {
        $this->markTestSkipped('Build the sidecar first.');
    }

    $token = 'test-sidecar-secret-'.bin2hex(random_bytes(8));
    $command = [
        '/usr/bin/env',
        'TEST_BRIDGE_TOKEN='.$token,
        $sidecarBinary,
        '--listen',
        'tcp://127.0.0.1:0',
        '--auth-token-env',
        'TEST_BRIDGE_TOKEN',
        '--block-private-networks',
    ];
    $sidecar = ProcessHelper::startAndWaitReady($command);

    try {
        // 1. Unauthenticated request must be rejected with UNAUTHORIZED.
        $unauthTransport = new SidecarTransport(endpoint: $sidecar->readyEndpoint, authToken: null);
        expect(fn () => $unauthTransport->call('system', 'health'))
            ->toThrow(SidecarTransportException::class, 'UNAUTHORIZED');

        // 2. Wrong token must be rejected with UNAUTHORIZED.
        $wrongTransport = new SidecarTransport(endpoint: $sidecar->readyEndpoint, authToken: 'wrong-token');
        expect(fn () => $wrongTransport->call('system', 'health'))
            ->toThrow(SidecarTransportException::class, 'UNAUTHORIZED');

        // 3. Valid token succeeds and reports auth_enabled + SSRF settings.
        $authTransport = new SidecarTransport(endpoint: $sidecar->readyEndpoint, authToken: $token);
        $client = new LaravelRustHttpClient($authTransport);
        $health = $client->health();

        expect($health['auth_enabled'])->toBeTrue()
            ->and($health['security']['block_private_networks'])->toBeTrue();

        // 4. SSRF policy blocks literal private/metadata IPs AND hostname DNS resolution to loopback.
        $batch = $client->sendBatch([
            HttpBatchRequest::get('loopback', 'http://127.0.0.1:80/secret'),
            HttpBatchRequest::get('metadata', 'http://169.254.169.254/latest/meta-data/'),
            HttpBatchRequest::get('localhost_dns', 'http://localhost:80/secret'),
        ]);

        expect($batch->get('loopback')?->ok)->toBeFalse()
            ->and($batch->get('loopback')?->errorKind)->toBe('policy_blocked')
            ->and($batch->get('metadata')?->ok)->toBeFalse()
            ->and($batch->get('metadata')?->errorKind)->toBe('policy_blocked')
            ->and($batch->get('localhost_dns')?->ok)->toBeFalse()
            ->and($batch->get('localhost_dns')?->errorKind)->toBe('policy_blocked');
    } finally {
        $sidecar->stop();
    }
});

it('never retries non-idempotent sidecar calls after a reused socket drops, but retries idempotent calls once', function (): void {
    $root = dirname(__DIR__, 2);

    // 1. Non-idempotent (default) call must NOT retry on dropped reused socket (prevents duplicate writes).
    $mockA = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        $root.'/tests/Support/drop_after_first_sidecar.php',
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $mockA->readyEndpoint, persistent: true);

        // Warm up persistent socket on connection #1.
        $warmup = $transport->call('system', 'warmup', [], idempotent: true);
        expect($warmup['conn'])->toBe(1);

        // Next call reuses connection #1; server receives it and drops without replying.
        // Because idempotent defaults to false, transport MUST throw without re-sending.
        expect(fn () => $transport->call('orders', 'charge', ['amount' => 100]))
            ->toThrow(SidecarTransportException::class, 'closed the connection before sending a response');

        // Confirm on a fresh connection that the server received `charge` exactly ONCE (no duplicate write).
        $audit = $transport->call('system', 'audit', [], idempotent: true);
        expect($audit['counts']['charge'] ?? 0)->toBe(1);
    } finally {
        $mockA->stop();
    }

    // 2. Explicit idempotent call DOES reconnect and retry once cleanly after reused socket drops.
    $mockB = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        $root.'/tests/Support/drop_after_first_sidecar.php',
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $mockB->readyEndpoint, persistent: true);
        $warmup = $transport->call('system', 'warmup', [], idempotent: true);
        expect($warmup['conn'])->toBe(1);

        $retried = $transport->call('system', 'health', [], idempotent: true);
        expect($retried['conn'])->toBe(2)
            ->and($retried['counts']['health'] ?? 0)->toBe(2);
    } finally {
        $mockB->stop();
    }
});

it('marks only read-only HTTP batches as idempotent in LaravelRustHttpClient', function (): void {
    $recorded = [];
    $spyTransport = new class($recorded) implements SidecarTransportInterface
    {
        /** @param list<bool> $recorded */
        public function __construct(public array &$recorded) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            $this->recorded[] = $idempotent;

            return ['responses' => [], 'total_duration_ms' => 1.0, 'crate_name' => 'laravel-rust', 'crate_version' => '0.1.4'];
        }

        public function disconnect(): void {}
    };

    $client = new LaravelRustHttpClient($spyTransport);

    // Pure GET batch is safe/idempotent.
    $client->sendBatch([
        HttpBatchRequest::get('a', 'https://example.com/a'),
        HttpBatchRequest::get('b', 'https://example.com/b'),
    ]);

    // Mixed batch containing POST is NOT idempotent.
    $client->sendBatch([
        HttpBatchRequest::get('a', 'https://example.com/a'),
        HttpBatchRequest::postJson('write', 'https://example.com/orders', ['total' => 42]),
    ]);

    expect($recorded)->toBe([true, false]);
});
