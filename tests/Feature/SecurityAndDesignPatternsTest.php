<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\HttpBatchRequest;
use Olgun\RustBridge\Data\ImageVariantBatch;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Jobs\GenerateScreenshotVariantsJob;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Sidecar\LaravelRustHttpClient;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Support\ImageInputValidator;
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
    $detector = new NativeExtensionDetector;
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
        public function call(string $module, string $action, array $payload = []): array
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

        public function call(string $module, string $action, array $payload = []): array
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

it('dispatches NativeFallbackTriggered event once and supports custom drivers via BridgeManager and RustBridge facade', function (): void {
    Event::fake([NativeFallbackTriggered::class]);

    $this->app->singleton(NativeExtensionDetector::class, fn () => new NativeExtensionDetector(
        extensionLoadedProbe: fn (): bool => false,
    ));
    $this->app->forgetInstance(BridgeManager::class);
    config()->set('rust_bridge.native.backend', 'auto');

    $resolved = RustBridge::images();
    expect($resolved->backendName())->toBe('php-gd');
    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 1);

    // Second resolution in same process does not spam fallback events.
    RustBridge::images();
    Event::assertDispatchedTimes(NativeFallbackTriggered::class, 1);

    // Custom driver extension via Manager pattern.
    RustBridge::extendImageDriver('custom-stub', fn () => new class implements ImageVariantGenerator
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
    });

    expect(RustBridge::images('custom-stub')->backendName())->toBe('custom-stub');
});

it('runs rust-bridge:status Artisan command cleanly', function (): void {
    $this->artisan('rust-bridge:status', ['--no-probe' => true])
        ->expectsOutputToContain('Configured native mode')
        ->expectsOutputToContain('Image security limits')
        ->assertSuccessful();
});

it('enforces constant-time sidecar auth token and SSRF private-network blocking end-to-end', function (): void {
    $root = dirname(__DIR__, 2);
    $sidecarBinary = $root.'/target/release/laravel-rust-bridge-sidecar';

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
