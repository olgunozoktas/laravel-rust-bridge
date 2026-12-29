<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Event;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Events\NativeFallbackTriggered;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelRustHttpClient;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Native\NativeExtensionStatus;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

function makeWave44CorruptIdatPng(int $width, int $height): string
{
    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    };

    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', $ihdr)
        .$chunk('IDAT', "\xDE\xAD\xBE\xEF")
        .$chunk('IEND', '');
}

// ---------------------------------------------------------------------------
// Finding 1 (P1): PipelinedExchange::run() marks early-reply unwritten frames dirty
// ---------------------------------------------------------------------------

it('marks PipelinedExchange::run() dirty when early replies arrive before all request frames are written', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->toBeArray();
    [$client, $server] = $pair;

    try {
        // Pre-queue 2 complete reply lines on the server side before the client finishes writing 2 large frames.
        // Because PipelinedExchange writes at most WRITE_CHUNK_BYTES (64 KiB) per select tick, a 256 KiB frame
        // cannot finish writing on the first tick while fread() immediately consumes both queued replies.
        fwrite($server, "{\"id\":\"r1\",\"ok\":true,\"result\":{}}\n{\"id\":\"r2\",\"ok\":true,\"result\":{}}\n");

        $largeFrame1 = "{\"id\":\"r1\",\"module\":\"m\",\"action\":\"a\",\"payload\":{\"pad\":\"".str_repeat('A', 200_000)."\"}}\n";
        $largeFrame2 = "{\"id\":\"r2\",\"module\":\"m\",\"action\":\"a\",\"payload\":{\"pad\":\"".str_repeat('B', 200_000)."\"}}\n";

        $result = PipelinedExchange::run($client, [$largeFrame1, $largeFrame2], 65_536, 2.0);

        expect($result['stop'])->toBeNull()
            ->and($result['lines'])->toHaveCount(2)
            ->and($result['clean'])->toBeFalse();
    } finally {
        fclose($client);
        fclose($server);
    }
});

it('disconnects persistent SidecarTransport after an early-reply pipelined batch instead of reusing a desynced socket', function (): void {
    $server = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $connNum = 0;
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $c = @stream_socket_accept($s, 1.0);
            if (! $c) {
                continue;
            }
            $connNum++;
            if ($connNum === 1) {
                // Immediately send 2 replies BEFORE reading the client's 2 large pipelined frames.
                fwrite($c, "{\"id\":\"r1\",\"ok\":true,\"result\":{\"conn\":1}}\n{\"id\":\"r2\",\"ok\":true,\"result\":{\"conn\":1}}\n");
                fflush($c);
                // Keep socket open briefly so a buggy client would attempt to reuse this desynced socket.
                usleep(200_000);
                fclose($c);
            } else {
                $line = fgets($c);
                if (is_string($line)) {
                    $req = json_decode($line, true);
                    fwrite($c, json_encode([
                        'id' => $req['id'] ?? '',
                        'ok' => true,
                        'result' => ['conn' => $connNum],
                    ])."\n");
                }
                fclose($c);
                break;
            }
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $server->readyEndpoint, persistent: true, readTimeoutSeconds: 2.0);
        $pad = str_repeat('X', 200_000);

        $replies = $transport->callMany([
            new SidecarCall('demo', 'one', ['pad' => $pad]),
            new SidecarCall('demo', 'two', ['pad' => $pad]),
        ]);

        expect($replies)->toHaveCount(2)
            ->and($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->isOk())->toBeTrue();

        // Because $clean was false, the transport MUST have closed connection #1; the next call opens connection #2.
        $next = $transport->call('demo', 'ping', [], idempotent: true);
        expect($next['conn'])->toBe(2);
    } finally {
        $server->stop();
    }
});

// ---------------------------------------------------------------------------
// Finding 2 (P1): Octane sandbox preserves boot-time register() precedence when config is unchanged
// ---------------------------------------------------------------------------

it('inherits boot-time SidecarManager::register() overrides in unmodified Octane sandboxes and isolates true tenant overrides', function (): void {
    $root = clone $this->app;
    $rootConfig = new ConfigRepository([
        'rust_bridge' => [
            'sidecars' => [
                'payments' => [
                    'endpoint' => 'tcp://127.0.0.1:7001',
                    'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 2, 'cooldown_seconds' => 60.0],
                ],
            ],
        ],
    ]);
    $root->instance('config', $rootConfig);

    $manager = new SidecarManager($root);

    // Boot-time programmatic override (e.g. AppServiceProvider::boot()) takes precedence over config file.
    $bootOverride = new SidecarEndpointConfig(
        endpoint: 'tcp://127.0.0.1:7999',
        circuitBreakerEnabled: true,
        circuitBreakerFailureThreshold: 2,
        circuitBreakerCooldownSeconds: 60.0,
    );
    $manager->register('payments', $bootOverride);

    $rootTransport = $manager->connection('payments', $root);
    expect($rootTransport)->toBeInstanceOf(CircuitBreakerTransport::class);

    // 1. Unmodified Octane sandbox has a cloned copy of the original config array (7001), identical to root's config.
    $unmodifiedSandbox = clone $root;
    $unmodifiedSandbox->instance('config', new ConfigRepository([
        'rust_bridge' => [
            'sidecars' => [
                'payments' => [
                    'endpoint' => 'tcp://127.0.0.1:7001',
                    'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 2, 'cooldown_seconds' => 60.0],
                ],
            ],
        ],
    ]));

    // Unmodified sandbox MUST inherit boot-time register() override and share root's exact transport/circuit breaker.
    $sandboxTransport = $manager->connection('payments', $unmodifiedSandbox);
    expect($sandboxTransport)->toBe($rootTransport);

    // 2. Tenant-modified Octane sandbox explicitly changes the config array (7002): MUST stay isolated.
    $tenantSandbox = clone $root;
    $tenantSandbox->instance('config', new ConfigRepository([
        'rust_bridge' => [
            'sidecars' => [
                'payments' => [
                    'endpoint' => 'tcp://127.0.0.1:7002',
                    'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 2, 'cooldown_seconds' => 60.0],
                ],
            ],
        ],
    ]));

    $tenantTransport = $manager->connection('payments', $tenantSandbox);
    expect($tenantTransport)->not->toBe($rootTransport);

    $manager->disconnectAll();
});

// ---------------------------------------------------------------------------
// Finding 3 (P1): Malformed `://`-in-password URL credential redaction in PHP
// ---------------------------------------------------------------------------

it('redacts malformed `://`-in-password credentials in HttpBatchRequest and HttpBatchResponse without corrupting chained URLs', function (): void {
    $cases = [
        'https://alice:foo://bar@badhost/v1' => 'https://badhost/v1',
        'https://alice://bar@badhost/v1' => 'https://badhost/v1',
        'https://alice:a://b://c@badhost/v1' => 'https://badhost/v1',
        'https://alice:p@ss://word@badhost/v1' => 'https://badhost/v1',
        'https://alice:foo://b ar@bad host/v1' => 'https://bad host/v1',
        'https://alice:foo://bar@badhost/proxy/https://bob:pw2@internal.svc/v1' => 'https://badhost/proxy/https://internal.svc/v1',
        'http://127.0.0.1:45503/proxy/https://alice:foo://bar@internal.svc/v1' => 'http://127.0.0.1:45503/proxy/https://internal.svc/v1',
    ];

    foreach ($cases as $raw => $expected) {
        $redacted = HttpBatchRequest::redactUrlCredentials($raw);
        expect($redacted)->toBe($expected)
            ->and($redacted)->not->toContain('alice')
            ->and($redacted)->not->toContain('foo')
            ->and($redacted)->not->toContain('pw2');

        $req = HttpBatchRequest::get('k', $raw);
        expect($req->__debugInfo()['url'])->toBe($expected);

        $res = HttpBatchResponse::fromPayload(['key' => 'k', 'ok' => false, 'url' => $raw, 'headers' => []]);
        expect($res->__debugInfo()['url'])->toBe($expected);
    }

    // Must not cross a newline to match `@` on a later line.
    $multiline = "https://alice:foo://bar\ncontact ops@example.com";
    expect(HttpBatchRequest::redactUrlCredentials($multiline))->toContain('contact ops@example.com');

    // Legitimate chained URLs with `@` in query string remain intact while inner credentials are redacted.
    $chained = 'https://proxy.example.com/fetch?next=https://alice:secret@internal.svc/v1&email=bob@example.com';
    expect(HttpBatchRequest::redactUrlCredentials($chained))
        ->toBe('https://proxy.example.com/fetch?next=https://internal.svc/v1&email=bob@example.com');
});

// ---------------------------------------------------------------------------
// Finding 4 (P2): Pre-decode image target & aggregate output pixel limits in GD generator
// ---------------------------------------------------------------------------

it('rejects oversized single-target and aggregate output pixel budgets in GdImageVariantGenerator BEFORE imagecreatefromstring()', function (): void {
    $corrupt100x100 = makeWave44CorruptIdatPng(100, 100);
    $validator = new ImageInputValidator(
        maxSourcePixels: 50_000,
        maxTotalOutputPixels: 60_000,
    );
    $generator = new GdImageVariantGenerator($validator);

    // Non-tautological baseline: in-budget width passes pre-decode checks and hits imagecreatefromstring() failure.
    expect(fn () => $generator->generateWebpVariants($corrupt100x100, [50]))
        ->toThrow(InvalidImageInputException::class, 'Failed to decode input image bytes with PHP GD.');

    // Single target exceeding maxSourcePixels (300x300 = 90_000 > 50_000) fails BEFORE imagecreatefromstring().
    expect(fn () => $generator->generateWebpVariants($corrupt100x100, [300]))
        ->toThrow(InvalidImageInputException::class, 'exceeding maximum pixel limit');

    // Multi-variant batch (200x200 + 180x180 = 72_400 > 60_000) fails BEFORE imagecreatefromstring().
    expect(fn () => $generator->generateWebpVariants($corrupt100x100, [200, 180]))
        ->toThrow(InvalidImageInputException::class, 'exceeding aggregate output limit');

    // Extreme aspect ratio (10x1000 -> width 200 implies 20_000px height > MAX_DIMENSION) fails BEFORE decode.
    $corruptTall = makeWave44CorruptIdatPng(10, 1000);
    $defaultGenerator = new GdImageVariantGenerator;
    expect(fn () => $defaultGenerator->generateWebpVariants($corruptTall, [200]))
        ->toThrow(InvalidImageInputException::class, 'would exceed maximum height');
});

// ---------------------------------------------------------------------------
// Finding 5 (P2): #[\SensitiveParameter] on pipelined & response DTO parameters
// ---------------------------------------------------------------------------

it('annotates SidecarCall, callMany(), and HttpBatchResponse sensitive parameters with #[\SensitiveParameter]', function (): void {
    $assertSensitive = static function (string $class, string $method, string $paramName): void {
        $ref = new ReflectionMethod($class, $method);
        $found = null;
        foreach ($ref->getParameters() as $param) {
            if ($param->getName() === $paramName) {
                $found = $param;
                break;
            }
        }
        expect($found)->not->toBeNull("Missing parameter \${$paramName} on {$class}::{$method}");
        expect($found->getAttributes(SensitiveParameter::class))->not->toBeEmpty(
            "Expected #[\\SensitiveParameter] on {$class}::{$method}(\${$paramName})",
        );
    };

    $assertSensitive(SidecarCall::class, '__construct', 'payload');
    $assertSensitive(SidecarTransport::class, 'callMany', 'calls');
    $assertSensitive(CircuitBreakerTransport::class, 'callMany', 'calls');
    $assertSensitive(HttpBatchResponse::class, '__construct', 'url');
    $assertSensitive(HttpBatchResponse::class, '__construct', 'headers');
    $assertSensitive(HttpBatchResponse::class, 'fromPayload', 'payload');

    // Runtime verification with zend.exception_ignore_args=0: stack traces mask sensitive arguments.
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $script = sprintf(
        <<<'PHP'
        require %s;
        try {
            new %s('', 'action', ['secret' => 'SIDECAR_CALL_SECRET_991']);
        } catch (Throwable $e) {
            echo $e->getTraceAsString(), "\n";
        }
        try {
            (new %s(endpoint: 'tcp://127.0.0.1:1', maxBatchCalls: 1))->callMany([
                new %s('m', 'a', ['token' => 'CALLMANY_SECRET_992']),
                new %s('m', 'b', ['token' => 'CALLMANY_SECRET_993']),
            ]);
        } catch (Throwable $e) {
            echo $e->getTraceAsString(), "\n";
        }
        PHP,
        var_export($autoload, true),
        SidecarCall::class,
        SidecarTransport::class,
        SidecarCall::class,
        SidecarCall::class,
    );
    $output = shell_exec(escapeshellarg(PHP_BINARY).' -d zend.exception_ignore_args=0 -r '.escapeshellarg($script));
    expect(is_string($output))->toBeTrue()
        ->and($output)->toContain('SensitiveParameterValue')
        ->and($output)->not->toContain('SIDECAR_CALL_SECRET_991')
        ->and($output)->not->toContain('CALLMANY_SECRET_992')
        ->and($output)->not->toContain('CALLMANY_SECRET_993');
});

// ---------------------------------------------------------------------------
// Finding 6 (P2): Numeric string header keys do not throw TypeError in LaravelRustHttpClient
// ---------------------------------------------------------------------------

it('accepts numeric string header keys in LaravelRustHttpClient::sendBatch() without throwing TypeError', function (): void {
    $capturedPayload = null;
    $fakeTransport = new class($capturedPayload) implements SidecarTransportInterface
    {
        public function __construct(public mixed &$captured) {}

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            $this->captured = $payload;

            return [
                'responses' => [[
                    'key' => 'num-hdr',
                    'ok' => true,
                    'status' => 200,
                    'url' => 'https://api.example.com/v1',
                    'headers' => ['content-type' => 'application/json'],
                    'body' => '{}',
                    'duration_ms' => 1.0,
                ]],
                'total_duration_ms' => 1.0,
                'crate_name' => 'laravel-rust',
                'crate_version' => '0.1.4',
            ];
        }

        public function disconnect(): void {}
    };

    $client = new LaravelRustHttpClient($fakeTransport);
    $request = HttpBatchRequest::get('num-hdr', 'https://api.example.com/v1', [
        '123' => 'numeric-key-value',
        'X-Custom' => '456',
    ]);

    $result = $client->sendBatch([$request]);
    expect($result->responses['num-hdr']->successful())->toBeTrue()
        ->and($capturedPayload['requests'][0]['headers'][123])->toBe('numeric-key-value');
});

// ---------------------------------------------------------------------------
// Finding 7 (P2): SidecarPipelineInterface throws descriptive SidecarTransportException on non-pipeline override
// ---------------------------------------------------------------------------

it('throws descriptive SidecarTransportException instead of TypeError when an Octane sandbox overrides SidecarTransportInterface with a non-pipeline transport', function (): void {
    $nonPipelineTransport = new class implements SidecarTransportInterface
    {
        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return ['ok' => true];
        }

        public function disconnect(): void {}
    };

    $sandbox = clone $this->app;
    $sandbox->instance(SidecarTransportInterface::class, $nonPipelineTransport);

    // Resolving SidecarTransportInterface returns the non-pipeline override cleanly.
    expect($sandbox->make(SidecarTransportInterface::class))->toBe($nonPipelineTransport);

    // Resolving SidecarPipelineInterface throws descriptive SidecarTransportException (never raw TypeError).
    expect(fn () => $sandbox->make(SidecarPipelineInterface::class))
        ->toThrow(SidecarTransportException::class, 'does not implement '.SidecarPipelineInterface::class);
});

// ---------------------------------------------------------------------------
// Finding 9 (P3): Domain-agnostic NativeFallbackTriggered default fallbackBackend = 'php'
// ---------------------------------------------------------------------------

it('uses domain-agnostic default fallbackBackend "php" on NativeFallbackTriggered', function (): void {
    $status = new NativeExtensionStatus(
        extension: 'generic_rust_ext',
        loaded: false,
        compatible: false,
        version: null,
        abiVersion: null,
        expectedAbiVersion: 1,
        reason: 'extension_not_loaded',
    );

    $event = new NativeFallbackTriggered($status);
    expect($event->fallbackBackend)->toBe('php');

    Event::fake([NativeFallbackTriggered::class]);
    $registry = new NativeExtensionRegistry($this->app);
    $registry->notifyFallbackOnce($status);

    Event::assertDispatched(
        NativeFallbackTriggered::class,
        fn (NativeFallbackTriggered $dispatched): bool => $dispatched->fallbackBackend === 'php',
    );
});
