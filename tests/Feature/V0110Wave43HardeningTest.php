<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\Jobs\GenerateScreenshotVariantsJob;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

/**
 * Spawns a lightweight NDJSON server reporting tenant identity, connection counter, and observed auth_token.
 */
function spawnWave43CountingServer(string $tenant): ProcessHelper
{
    return ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        sprintf(
            <<<'PHP'
            $s = stream_socket_server('tcp://127.0.0.1:0');
            echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
            flush();
            $deadline = microtime(true) + 10.0;
            stream_set_blocking($s, false);
            $clients = [];
            $connIds = [];
            $nextConn = 0;
            while (microtime(true) < $deadline) {
                $r = array_merge([$s], $clients);
                $w = null;
                $e = null;
                if (@stream_select($r, $w, $e, 0, 100_000) > 0) {
                    foreach ($r as $sock) {
                        if ($sock === $s) {
                            $c = @stream_socket_accept($s, 0);
                            if ($c) {
                                $nextConn++;
                                $clients[] = $c;
                                $connIds[(int) $c] = $nextConn;
                            }
                        } else {
                            $line = fgets($sock);
                            if ($line === false) {
                                unset($connIds[(int) $sock]);
                                fclose($sock);
                                $clients = array_values(array_filter($clients, static fn ($x) => $x !== $sock));
                                continue;
                            }
                            $req = json_decode($line, true);
                            $reply = json_encode([
                                'id' => $req['id'] ?? '',
                                'ok' => true,
                                'result' => [
                                    'tenant' => %s,
                                    'conn' => $connIds[(int) $sock] ?? 0,
                                    'token_seen' => $req['auth_token'] ?? null,
                                ],
                            ], JSON_THROW_ON_ERROR)."\n";
                            fwrite($sock, $reply);
                        }
                    }
                }
            }
            foreach ($clients as $c) {
                @fclose($c);
            }
            fclose($s);
            PHP,
            var_export($tenant, true),
        ),
    ]);
}

it('P1-2: SidecarEndpointConfig::equals() compares every field with constant-time token comparison', function (): void {
    $base = new SidecarEndpointConfig(
        endpoint: 'tcp://127.0.0.1:7878',
        authToken: 'secret-token-a',
        connectTimeoutSeconds: 2.0,
        readTimeoutSeconds: 30.0,
        persistent: true,
        circuitBreakerEnabled: true,
        circuitBreakerFailureThreshold: 5,
        circuitBreakerCooldownSeconds: 10.0,
        maxResponseBytes: 1_048_576,
        maxBatchCalls: 128,
        maxBatchResponseBytes: 8_388_608,
    );

    $identical = new SidecarEndpointConfig(
        endpoint: 'tcp://127.0.0.1:7878',
        authToken: '  secret-token-a  ',
        connectTimeoutSeconds: 2.0,
        readTimeoutSeconds: 30.0,
        persistent: true,
        circuitBreakerEnabled: true,
        circuitBreakerFailureThreshold: 5,
        circuitBreakerCooldownSeconds: 10.0,
        maxResponseBytes: 1_048_576,
        maxBatchCalls: 128,
        maxBatchResponseBytes: 8_388_608,
    );

    expect($base->equals($identical))->toBeTrue()
        ->and((new SidecarEndpointConfig('tcp://127.0.0.1:7878'))->equals(new SidecarEndpointConfig('tcp://127.0.0.1:7878')))->toBeTrue();

    // Every differing field must produce false.
    $variants = [
        new SidecarEndpointConfig('tcp://127.0.0.1:7879', 'secret-token-a', 2.0, 30.0, true, true, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-b', 2.0, 30.0, true, true, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', null, 2.0, 30.0, true, true, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 3.0, 30.0, true, true, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 15.0, true, true, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, false, true, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, true, false, 5, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, true, true, 3, 10.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, true, true, 5, 20.0, 1_048_576, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, true, true, 5, 10.0, 2_097_152, 128, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, true, true, 5, 10.0, 1_048_576, 64, 8_388_608),
        new SidecarEndpointConfig('tcp://127.0.0.1:7878', 'secret-token-a', 2.0, 30.0, true, true, 5, 10.0, 1_048_576, 128, 4_194_304),
    ];

    foreach ($variants as $variant) {
        expect($base->equals($variant))->toBeFalse()
            ->and($variant->equals($base))->toBeFalse();
    }
});

it('P1-2: reuses persistent root sockets and shared CircuitBreakerTransport for matching Octane sandboxes while isolating tenant overrides', function (): void {
    $rootServer = spawnWave43CountingServer('root-shared');
    $tenantServer = spawnWave43CountingServer('tenant-override');

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecar.endpoint', $rootServer->readyEndpoint);
        $rootConfig->set('rust_bridge.sidecar.auth_token', 'shared-token');
        $rootConfig->set('rust_bridge.sidecar.persistent', true);
        $rootConfig->set('rust_bridge.sidecars.billing', [
            'endpoint' => $rootServer->readyEndpoint,
            'auth_token' => 'shared-billing-token',
            'persistent' => true,
        ]);

        /** @var SidecarManager $manager */
        $manager = $this->app->make(SidecarManager::class);

        // Single-tenant Sandbox 1 & Sandbox 2 have identical config to root.
        $sandbox1 = clone $this->app;
        $sandbox1->instance('config', new ConfigRepository($rootConfig->all()));

        $sandbox2 = clone $this->app;
        $sandbox2->instance('config', new ConfigRepository($rootConfig->all()));

        // Tenant-override Sandbox 3 changes endpoint + token.
        $sandbox3 = clone $this->app;
        $sandbox3Config = new ConfigRepository($rootConfig->all());
        $sandbox3Config->set('rust_bridge.sidecar.endpoint', $tenantServer->readyEndpoint);
        $sandbox3Config->set('rust_bridge.sidecar.auth_token', 'tenant-override-token');
        $sandbox3Config->set('rust_bridge.sidecars.billing', [
            'endpoint' => $tenantServer->readyEndpoint,
            'auth_token' => 'tenant-billing-token',
            'persistent' => true,
        ]);
        $sandbox3->instance('config', $sandbox3Config);

        // Sandbox 4 removes named sidecar `billing` (must fail closed).
        $sandbox4 = clone $this->app;
        $sandbox4Config = new ConfigRepository($rootConfig->all());
        $sandbox4Config->set('rust_bridge.sidecars', []);
        $sandbox4->instance('config', $sandbox4Config);

        // 1. Default sidecar: Sandbox 1 & Sandbox 2 reuse root transport AND the exact same TCP connection (conn === 1).
        $rootDefault = $this->app->make(SidecarTransportInterface::class);
        $s1Default = $sandbox1->make(SidecarTransportInterface::class);
        $s1Pipeline = $sandbox1->make(SidecarPipelineInterface::class);

        expect($s1Default)->toBe($rootDefault)
            ->and($s1Pipeline)->toBe($rootDefault)
            ->and($s1Default->call('system', 'whoami'))->toBe([
                'tenant' => 'root-shared',
                'conn' => 1,
                'token_seen' => 'shared-token',
            ]);

        // RequestTerminated for matching Sandbox 1 MUST NOT close root's shared socket.
        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox1]]);
        expect($rootDefault->__debugInfo()['connected'])->toBeTrue();

        $s2Default = $sandbox2->make(SidecarTransportInterface::class);
        expect($s2Default)->toBe($rootDefault)
            ->and($s2Default->call('system', 'whoami'))->toBe([
                'tenant' => 'root-shared',
                'conn' => 1,
                'token_seen' => 'shared-token',
            ]);

        // 2. Named sidecar: matching sandboxes reuse root named transport & TCP connection (conn === 2).
        $s1Billing = $manager->connection('billing', $sandbox1);
        $rootBilling = $manager->connection('billing');
        expect($s1Billing)->toBe($rootBilling)
            ->and($s1Billing->call('billing', 'whoami'))->toBe([
                'tenant' => 'root-shared',
                'conn' => 2,
                'token_seen' => 'shared-billing-token',
            ]);

        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox1]]);
        expect($manager->connection('billing', $sandbox2))->toBe($rootBilling)
            ->and($manager->connection('billing', $sandbox2)->call('billing', 'whoami'))->toBe([
                'tenant' => 'root-shared',
                'conn' => 2,
                'token_seen' => 'shared-billing-token',
            ]);

        // 3. Tenant override Sandbox 3 stays strictly isolated and disconnects on RequestTerminated.
        $s3Default = $sandbox3->make(SidecarTransportInterface::class);
        $s3Billing = $manager->connection('billing', $sandbox3);
        expect($s3Default)->not->toBe($rootDefault)
            ->and($s3Billing)->not->toBe($rootBilling)
            ->and($s3Default->call('system', 'whoami'))->toBe([
                'tenant' => 'tenant-override',
                'conn' => 1,
                'token_seen' => 'tenant-override-token',
            ])
            ->and($s3Billing->call('billing', 'whoami'))->toBe([
                'tenant' => 'tenant-override',
                'conn' => 2,
                'token_seen' => 'tenant-billing-token',
            ]);

        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox3]]);
        expect($s3Default->__debugInfo()['connected'])->toBeFalse()
            ->and($s3Billing->__debugInfo()['connected'])->toBeFalse()
            ->and($rootDefault->__debugInfo()['connected'])->toBeTrue()
            ->and($rootBilling->__debugInfo()['connected'])->toBeTrue();

        // 4. Sandbox 4 removing `billing` still fails closed.
        expect(fn () => $manager->connection('billing', $sandbox4))
            ->toThrow(InvalidArgumentException::class, 'Sidecar connection "billing" is not registered.');

        // 5. WorkerStopping disconnects root shared sockets cleanly.
        event('Laravel\Octane\Events\WorkerStopping');
        expect($rootDefault->__debugInfo()['connected'])->toBeFalse()
            ->and($rootBilling->__debugInfo()['connected'])->toBeFalse();
    } finally {
        $rootServer->stop();
        $tenantServer->stop();
    }
});

it('P1-2: preserves cross-request CircuitBreakerTransport state across single-tenant Octane sandboxes', function (): void {
    $deadEndpoint = Endpoints::closedTcp();

    /** @var ConfigRepository $rootConfig */
    $rootConfig = $this->app->make('config');
    $rootConfig->set('rust_bridge.sidecars.flaky', [
        'endpoint' => $deadEndpoint,
        'connect_timeout_seconds' => 0.2,
        'circuit_breaker' => [
            'enabled' => true,
            'failure_threshold' => 2,
            'cooldown_seconds' => 60.0,
        ],
    ]);

    /** @var SidecarManager $manager */
    $manager = $this->app->make(SidecarManager::class);

    $sandbox1 = clone $this->app;
    $sandbox1->instance('config', new ConfigRepository($rootConfig->all()));

    $sandbox2 = clone $this->app;
    $sandbox2->instance('config', new ConfigRepository($rootConfig->all()));

    $sandbox3 = clone $this->app;
    $sandbox3->instance('config', new ConfigRepository($rootConfig->all()));

    // Request 1 records failure #1 on shared root CircuitBreakerTransport.
    $b1 = $manager->connection('flaky', $sandbox1);
    expect($b1)->toBeInstanceOf(CircuitBreakerTransport::class);
    expect(fn () => $b1->call('flaky', 'ping'))->toThrow(SidecarTransportException::class);
    expect($b1->isOpen())->toBeFalse();
    event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox1]]);

    // Request 2 shares the same CircuitBreakerTransport, records failure #2, and opens the circuit!
    $b2 = $manager->connection('flaky', $sandbox2);
    expect($b2)->toBe($b1);
    expect(fn () => $b2->call('flaky', 'ping'))->toThrow(SidecarTransportException::class);
    expect($b2->isOpen())->toBeTrue();
    event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox2]]);

    // Request 3 immediately fast-fails with CIRCUIT_OPEN rather than resetting the breaker per request!
    $b3 = $manager->connection('flaky', $sandbox3);
    expect($b3)->toBe($b1)
        ->and($b3->isOpen())->toBeTrue();

    $caught = null;
    try {
        $b3->call('flaky', 'ping');
    } catch (SidecarTransportException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(SidecarTransportException::class)
        ->and($caught->getMessage())->toContain('Rust sidecar circuit breaker is open')
        ->and($caught->context())->toHaveKey('retry_after_seconds')
        ->and($caught->isTransportFailure())->toBeTrue();
});

it('P1-3: redacts malformed, user-only, and chained inner URL credentials and protects $url with SensitiveParameter', function (): void {
    $cases = [
        'https://alice:pa ss@example.com/v1' => 'https://example.com/v1',
        'https://alice:pa ss@bad host/v1' => 'https://bad host/v1',
        'https://secret_tok en@example.com/v1' => 'https://example.com/v1',
        'https://secret_tok en@bad host/v1' => 'https://bad host/v1',
        'https://alice:p?sec@badhost/v1' => 'https://badhost/v1',
        'http://127.0.0.1:8080/proxy/https://alice:pa ss@internal.svc/v1' => 'http://127.0.0.1:8080/proxy/https://internal.svc/v1',
        'http://127.0.0.1:8080/proxy/https://token_only sec@internal.svc/v1' => 'http://127.0.0.1:8080/proxy/https://internal.svc/v1',
        'http://127.0.0.1:8080/proxy/https://alice:p?sec@badhost/v1' => 'http://127.0.0.1:8080/proxy/https://badhost/v1',
        // Valid URL with `@` in query string and NO userinfo must remain intact.
        'https://api.example.com/v1/users?email=bob@example.com' => 'https://api.example.com/v1/users?email=bob@example.com',
        'http://127.0.0.1:8080/proxy/https://api.example.com/v1?email=bob@example.com' => 'http://127.0.0.1:8080/proxy/https://api.example.com/v1?email=bob@example.com',
    ];

    foreach ($cases as $raw => $expected) {
        $req = HttpBatchRequest::get('k', $raw);
        expect($req->__debugInfo()['url'])->toBe($expected, "Failed for raw URL: {$raw}");
    }

    // Verify #[\SensitiveParameter] on $url across __construct, get, and postJson.
    $refClass = new ReflectionClass(HttpBatchRequest::class);
    foreach (['__construct', 'get', 'postJson'] as $methodName) {
        $params = $refClass->getMethod($methodName)->getParameters();
        $urlParam = array_values(array_filter($params, static fn (ReflectionParameter $p): bool => $p->getName() === 'url'))[0] ?? null;
        expect($urlParam)->not->toBeNull();
        expect($urlParam->getAttributes(SensitiveParameter::class))->not->toBeEmpty();
    }

    // Verify exception stack traces with zend.exception_ignore_args=0 do not leak $url credentials.
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $script = sprintf(
        'require %s; try { %s::get("k", "https://alice:URL_TRACE_SECRET_888@api.example.com/v1", timeoutMs: -1); } catch (Throwable $e) { echo $e->getTraceAsString(); }',
        var_export($autoload, true),
        HttpBatchRequest::class,
    );
    $output = shell_exec(escapeshellarg(PHP_BINARY).' -d zend.exception_ignore_args=0 -r '.escapeshellarg($script));
    expect(is_string($output))->toBeTrue()
        ->and($output)->not->toContain('URL_TRACE_SECRET_888');
});

it('P2-1: redacts sensitive response headers and URL credentials in HttpBatchResponse::__debugInfo()', function (): void {
    $response = HttpBatchResponse::fromPayload([
        'key' => 'auth',
        'ok' => true,
        'status' => 200,
        'url' => 'https://alice:RESP_URL_PW_777@api.example.com/v1/login',
        'headers' => [
            'Content-Type' => 'application/json',
            'Set-Cookie' => 'session=super_secret_session_cookie; HttpOnly; Secure',
            'Authorization' => 'Bearer resp_secret_bearer',
            'Proxy-Authorization' => 'Basic cHJveHk6c2VjcmV0',
            'Cookie' => 'echo=secret_cookie',
            'X-Api-Key' => 'sk_live_resp_key',
            'X-Refresh-Token' => 'rtok_secret_999',
            'X-Webhook-Secret' => 'whsec_resp_secret',
            'X-Signing-Key' => 'sign_key_resp',
            'X-Request-Id' => 'req-resp-42',
        ],
        'body' => '{"ok":true}',
        'duration_ms' => 4.2,
    ]);

    $debug = $response->__debugInfo();
    expect($debug['url'])->toBe('https://api.example.com/v1/login')
        ->and($debug['headers']['Content-Type'])->toBe('application/json')
        ->and($debug['headers']['X-Request-Id'])->toBe('req-resp-42')
        ->and($debug['headers']['Set-Cookie'])->toBe('[REDACTED]')
        ->and($debug['headers']['Authorization'])->toBe('[REDACTED]')
        ->and($debug['headers']['Proxy-Authorization'])->toBe('[REDACTED]')
        ->and($debug['headers']['Cookie'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Api-Key'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Refresh-Token'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Webhook-Secret'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Signing-Key'])->toBe('[REDACTED]');

    $dumped = print_r($response, true);
    foreach ([
        'RESP_URL_PW_777',
        'super_secret_session_cookie',
        'resp_secret_bearer',
        'cHJveHk6c2VjcmV0',
        'secret_cookie',
        'sk_live_resp_key',
        'rtok_secret_999',
        'whsec_resp_secret',
        'sign_key_resp',
    ] as $secret) {
        expect($dumped)->not->toContain($secret);
    }
});

it('P2-2: native ext-php-rs validates widths ZendHashTable length inside catch_unwind before allocating', function (): void {
    if (! extension_loaded(ImageVariantsServiceProvider::EXTENSION_NAME)) {
        $this->markTestSkipped('Run with `-d extension=target/release/liblaravel_rust_image_variants.{so,dylib}` to execute native extension tests.');
    }

    $png = $this->syntheticPng(200, 100);

    // Oversized array with non-integer trailing values: length check triggers BEFORE element conversion/allocation!
    $oversized = array_fill(0, 200, 'not-an-int');
    expect(fn () => laravel_rust_image_variants_generate_webp_variants($png, $oversized, 80, 0))
        ->toThrow(Exception::class, 'INVALID_INPUT: image security limit exceeded: requested 200 variants exceeds maximum 16');

    // Non-integer width within limit is cleanly rejected as INVALID_INPUT.
    expect(fn () => laravel_rust_image_variants_generate_webp_variants($png, ['768'], 80, 0))
        ->toThrow(Exception::class, 'INVALID_INPUT: every target width must be a positive 32-bit integer')
        ->and(fn () => laravel_rust_image_variants_generate_webp_variants($png, [120.5], 80, 0))
        ->toThrow(Exception::class, 'INVALID_INPUT: every target width must be a positive 32-bit integer');

    // Valid widths continue to work with zero extra allocation.
    $result = laravel_rust_image_variants_generate_webp_variants($png, [64, 128], 80, 0);
    expect(array_keys($result['variants']))->toBe([64, 128]);
});

it('P2-3: GenerateScreenshotVariantsJob enforces bounded readStream() against TOCTOU size inflation and closes stream in finally', function (): void {
    $maxInputBytes = 1024;
    $inflatedBytes = str_repeat('A', 20_000);
    $streamRef = null;
    $getCalled = false;

    $fakeDisk = new class($inflatedBytes, $streamRef, $getCalled) implements Filesystem
    {
        public function __construct(
            private readonly string $payload,
            public mixed &$streamRef,
            public bool &$getCalled,
        ) {}

        public function path($path): string { return (string) $path; }
        public function exists($path): bool { return true; }
        public function get($path): ?string
        {
            $this->getCalled = true;
            throw new RuntimeException('Unbounded get() must not be called when readStream() is available.');
        }
        public function readStream($path)
        {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $this->payload);
            rewind($stream);
            $this->streamRef = $stream;

            return $stream;
        }
        public function put($path, $contents, $options = []): bool { return true; }
        public function putFile($path, $file = null, $options = []): string|false { return false; }
        public function putFileAs($path, $file, $name = null, $options = []): string|false { return false; }
        public function writeStream($path, $resource, array $options = []): bool { return false; }
        public function getVisibility($path): string { return 'private'; }
        public function setVisibility($path, $visibility): bool { return true; }
        public function prepend($path, $data): bool { return false; }
        public function append($path, $data): bool { return false; }
        public function delete($paths): bool { return false; }
        public function copy($from, $to): bool { return false; }
        public function move($from, $to): bool { return false; }
        public function size($path): int { return 100; } // Lies about size (TOCTOU / stale metadata)
        public function lastModified($path): int { return 0; }
        public function files($directory = null, $recursive = false): array { return []; }
        public function allFiles($directory = null): array { return []; }
        public function directories($directory = null, $recursive = false): array { return []; }
        public function allDirectories($directory = null): array { return []; }
        public function makeDirectory($path): bool { return true; }
        public function deleteDirectory($directory): bool { return true; }
    };

    $factory = new class($fakeDisk) implements FilesystemFactory
    {
        public function __construct(private readonly Filesystem $disk) {}

        public function disk($name = null): Filesystem
        {
            return $this->disk;
        }
    };

    $job = new GenerateScreenshotVariantsJob(
        sourcePath: 'captures/toctou.png',
        outputDirectory: 'variants/toctou',
        disk: 's3',
    );

    $validator = new ImageInputValidator(maxInputBytes: $maxInputBytes);

    expect(fn () => $job->handle(new GdImageVariantGenerator, $factory, $validator))
        ->toThrow(InvalidImageInputException::class, 'exceeds maximum allowed limit (1024 bytes)');

    expect($getCalled)->toBeFalse()
        ->and(is_resource($streamRef))->toBeFalse();
});

it('P2-4: marks $payload as SensitiveParameter on SidecarTransport and CircuitBreakerTransport', function (): void {
    foreach ([
        [SidecarTransport::class, 'call'],
        [SidecarTransport::class, 'encodeFrame'],
        [CircuitBreakerTransport::class, 'call'],
    ] as [$class, $method]) {
        $param = new ReflectionParameter([$class, $method], 'payload');
        expect($param->getAttributes(SensitiveParameter::class))->not->toBeEmpty("{$class}::{$method}(\$payload) missing SensitiveParameter");
    }

    // Verify exception stack traces with zend.exception_ignore_args=0 redact $payload secrets.
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $script = sprintf(
        <<<'PHP'
        require %s;
        $transport = new %s(endpoint: 'tcp://127.0.0.1:1');
        $breaker = new %s(inner: $transport);
        try {
            $breaker->call('http', 'batch', ['secret' => 'PAYLOAD_TRACE_SECRET_555', 'bad' => NAN]);
        } catch (Throwable $e) {
            echo $e->getTraceAsString();
        }
        PHP,
        var_export($autoload, true),
        SidecarTransport::class,
        CircuitBreakerTransport::class,
    );
    $output = shell_exec(escapeshellarg(PHP_BINARY).' -d zend.exception_ignore_args=0 -r '.escapeshellarg($script));
    expect(is_string($output))->toBeTrue()
        ->and($output)->not->toContain('PAYLOAD_TRACE_SECRET_555')
        ->and($output)->toContain('SensitiveParameterValue');
});
