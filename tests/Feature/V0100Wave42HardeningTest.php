<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

/**
 * Spawns a lightweight NDJSON server reporting its tenant identity and observed auth_token.
 */
function spawnWave42TenantServer(string $tenant): ProcessHelper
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
            while (microtime(true) < $deadline) {
                $r = array_merge([$s], $clients);
                $w = null;
                $e = null;
                if (@stream_select($r, $w, $e, 0, 100_000) > 0) {
                    foreach ($r as $sock) {
                        if ($sock === $s) {
                            $c = @stream_socket_accept($s, 0);
                            if ($c) {
                                $clients[] = $c;
                            }
                        } else {
                            $line = fgets($sock);
                            if ($line === false) {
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

it('P0-2: isolates Octane default sidecar across sandboxes and closes sandbox default sockets on RequestTerminated', function (): void {
    $rootServer = spawnWave42TenantServer('root-default');
    $tenantAServer = spawnWave42TenantServer('tenant-a-default');
    $tenantBServer = spawnWave42TenantServer('tenant-b-default');

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecar.endpoint', $rootServer->readyEndpoint);
        $rootConfig->set('rust_bridge.sidecar.auth_token', 'root-default-token');
        $rootConfig->set('rust_bridge.sidecar.persistent', true);

        $sandboxA = clone $this->app;
        $sandboxAConfig = new ConfigRepository($rootConfig->all());
        $sandboxAConfig->set('rust_bridge.sidecar.endpoint', $tenantAServer->readyEndpoint);
        $sandboxAConfig->set('rust_bridge.sidecar.auth_token', 'tenant-a-default-token');
        $sandboxA->instance('config', $sandboxAConfig);

        $sandboxB = clone $this->app;
        $sandboxBConfig = new ConfigRepository($rootConfig->all());
        $sandboxBConfig->set('rust_bridge.sidecar.endpoint', $tenantBServer->readyEndpoint);
        $sandboxBConfig->set('rust_bridge.sidecar.auth_token', 'tenant-b-default-token');
        $sandboxB->instance('config', $sandboxBConfig);

        /** @var SidecarManager $manager */
        $manager = $this->app->make(SidecarManager::class);

        // 1. Sandbox A resolves via container interface AND via SidecarManager::connection('default', $sandboxA).
        $transportA = $sandboxA->make(SidecarTransportInterface::class);
        $pipelineA = $sandboxA->make(SidecarPipelineInterface::class);
        $managedA = $manager->connection('default', $sandboxA);

        expect($pipelineA)->toBe($transportA)
            ->and($managedA)->toBe($transportA)
            ->and($transportA->call('system', 'whoami'))->toBe([
                'tenant' => 'tenant-a-default',
                'token_seen' => 'tenant-a-default-token',
            ]);

        // 2. Sandbox B resolves its own isolated default sidecar (never poisoned by Sandbox A!).
        $transportB = $sandboxB->make(SidecarTransportInterface::class);
        expect($transportB)->not->toBe($transportA)
            ->and($transportB->call('system', 'whoami'))->toBe([
                'tenant' => 'tenant-b-default',
                'token_seen' => 'tenant-b-default-token',
            ]);

        // 3. Root resolves its own persistent default sidecar (never poisoned by Sandbox A or B!).
        $transportRoot = $this->app->make(SidecarTransportInterface::class);
        expect($transportRoot)->not->toBe($transportA)
            ->and($transportRoot)->not->toBe($transportB)
            ->and($transportRoot->call('system', 'whoami'))->toBe([
                'tenant' => 'root-default',
                'token_seen' => 'root-default-token',
            ]);

        expect($transportA->__debugInfo()['connected'])->toBeTrue()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue()
            ->and($transportRoot->__debugInfo()['connected'])->toBeTrue();

        // 4. RequestTerminated for Sandbox A closes Sandbox A's default socket while keeping Sandbox B & Root connected!
        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxA]]);

        expect($transportA->__debugInfo()['connected'])->toBeFalse()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue()
            ->and($transportRoot->__debugInfo()['connected'])->toBeTrue();

        // 5. WorkerStopping disconnects remaining Sandbox B & Root default sockets cleanly.
        event('Laravel\Octane\Events\WorkerStopping');

        expect($transportB->__debugInfo()['connected'])->toBeFalse()
            ->and($transportRoot->__debugInfo()['connected'])->toBeFalse();
    } finally {
        $rootServer->stop();
        $tenantAServer->stop();
        $tenantBServer->stop();
    }
});

it('P0-3: RequestTerminated never disconnects sibling sandbox sockets even when a sandbox has its own BridgeManager', function (): void {
    $tenantAServer = spawnWave42TenantServer('sibling-a');
    $tenantBServer = spawnWave42TenantServer('sibling-b');

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');

        $sandboxA = clone $this->app;
        $sandboxAConfig = new ConfigRepository($rootConfig->all());
        $sandboxAConfig->set('rust_bridge.sidecars.worker', [
            'endpoint' => $tenantAServer->readyEndpoint,
            'persistent' => true,
        ]);
        $sandboxA->instance('config', $sandboxAConfig);

        $sandboxB = clone $this->app;
        $sandboxBConfig = new ConfigRepository($rootConfig->all());
        $sandboxBConfig->set('rust_bridge.sidecars.worker', [
            'endpoint' => $tenantBServer->readyEndpoint,
            'persistent' => true,
        ]);
        $sandboxB->instance('config', $sandboxBConfig);

        /** @var SidecarManager $sharedSidecars */
        $sharedSidecars = $this->app->make(SidecarManager::class);

        // Bind a sandbox-local BridgeManager whose `$this->app === $sandboxA` sharing root SidecarManager.
        $sandboxABridge = new BridgeManager($sandboxA, sidecars: $sharedSidecars);
        $sandboxA->instance(BridgeManager::class, $sandboxABridge);

        $transportA = $sharedSidecars->connection('worker', $sandboxA);
        $transportB = $sharedSidecars->connection('worker', $sandboxB);

        expect($transportA->call('worker', 'ping'))->toBe(['tenant' => 'sibling-a', 'token_seen' => null])
            ->and($transportB->call('worker', 'ping'))->toBe(['tenant' => 'sibling-b', 'token_seen' => null])
            ->and($transportA->__debugInfo()['connected'])->toBeTrue()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue();

        // Direct flushResolvedModules($sandboxA) on sandboxA's BridgeManager MUST NOT escalate to disconnectAllSandboxes()!
        $sandboxABridge->flushResolvedModules($sandboxA);

        expect($transportA->__debugInfo()['connected'])->toBeFalse()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue();

        // Reconnect Sandbox A and fire Octane RequestTerminated for Sandbox A — Sandbox B must remain connected!
        $transportA2 = $sharedSidecars->connection('worker', $sandboxA);
        expect($transportA2->call('worker', 'ping'))->toBe(['tenant' => 'sibling-a', 'token_seen' => null])
            ->and($transportA2->__debugInfo()['connected'])->toBeTrue();

        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxA]]);

        expect($transportA2->__debugInfo()['connected'])->toBeFalse()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue();

        $sharedSidecars->disconnectAll();
        expect($transportB->__debugInfo()['connected'])->toBeFalse();
    } finally {
        $tenantAServer->stop();
        $tenantBServer->stop();
    }
});

it('P1-1: enforces aggregate maxTotalOutputPixels and maxVariants upper clamp across PHP GD and native ext-php-rs', function (): void {
    $defaultValidator = new ImageInputValidator;
    expect($defaultValidator->maxTotalOutputPixels)->toBe(80_000_000)
        ->and($defaultValidator->maxVariants)->toBe(16);

    $clampedValidator = new ImageInputValidator(
        maxVariants: PHP_INT_MAX,
        maxTotalOutputPixels: PHP_INT_MAX,
    );
    expect($clampedValidator->maxVariants)->toBe(ImageInputValidator::MAX_ALLOWED_VARIANTS)
        ->and($clampedValidator->maxTotalOutputPixels)->toBe(ImageInputValidator::MAX_TOTAL_OUTPUT_PIXELS_LIMIT);

    expect(fn () => new ImageInputValidator(maxTotalOutputPixels: 0))
        ->toThrow(InvalidImageInputException::class, 'maxTotalOutputPixels must be a positive integer.');

    // Multi-variant upscaling bomb on GD: 100x100 source (10K px) requested at 4 widths ~6000px each
    // (each 36 MP < 40 MP maxSourcePixels, but aggregate 144 MP > 80 MP maxTotalOutputPixels).
    $smallPng = $this->syntheticPng(100, 100);
    $gd = new GdImageVariantGenerator;

    expect(fn () => $gd->generateWebpVariants($smallPng, [6000, 6001, 6002, 6003], 80, 0))
        ->toThrow(InvalidImageInputException::class, 'exceeding aggregate output limit');

    // Also test native ext-php-rs boundary when extension is loaded.
    if (extension_loaded(ImageVariantsServiceProvider::EXTENSION_NAME)) {
        expect(fn () => laravel_rust_image_variants_generate_webp_variants($smallPng, [6000, 6001, 6002, 6003], 80, 0))
            ->toThrow(Exception::class, 'aggregate output limit');

        // Passing max_variants > 64 is upper-clamped to 64 in ext/src/lib.rs.
        $widths65 = range(1, 65);
        expect(fn () => laravel_rust_image_variants_generate_webp_variants($smallPng, $widths65, 80, 0, ['max_variants' => 10_000]))
            ->toThrow(Exception::class, 'exceeds maximum 64');

        // Custom max_total_output_pixels limit is honored by native ext.
        expect(fn () => laravel_rust_image_variants_generate_webp_variants($smallPng, [50, 60], 80, 0, ['max_total_output_pixels' => 5_000]))
            ->toThrow(Exception::class, 'aggregate output limit');
    }
});

it('P1-2: redacts URL credentials and sensitive headers in HttpBatchRequest::__debugInfo() and SensitiveParameter stack traces', function (): void {
    $req = new HttpBatchRequest(
        key: 'charge',
        url: 'https://alice:TOP_SECRET_URL_PW@api.example.com/v1/charges?email=bob@example.com',
        method: 'POST',
        headers: [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer live_bearer_secret_999',
            'Proxy-Authorization' => 'Basic cHJveHk6c2VjcmV0',
            'Cookie' => 'session=secret_cookie_123',
            'X-Api-Key' => 'sk_live_key_456',
            'X-Session-Token' => 'sess_tok_789',
            'X-Webhook-Secret' => 'whsec_secret_000',
            'X-Custom-Key' => 'custom_key_111',
            'X-Request-Id' => 'req-visible-99',
        ],
        body: '{"amount":42}',
        contentType: 'application/json',
        timeoutMs: 2_000,
    );

    $debug = $req->__debugInfo();
    expect($debug['url'])->toBe('https://api.example.com/v1/charges?email=bob@example.com')
        ->and($debug['headers']['Accept'])->toBe('application/json')
        ->and($debug['headers']['X-Request-Id'])->toBe('req-visible-99')
        ->and($debug['headers']['Authorization'])->toBe('[REDACTED]')
        ->and($debug['headers']['Proxy-Authorization'])->toBe('[REDACTED]')
        ->and($debug['headers']['Cookie'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Api-Key'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Session-Token'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Webhook-Secret'])->toBe('[REDACTED]')
        ->and($debug['headers']['X-Custom-Key'])->toBe('[REDACTED]');

    $dumped = print_r($req, true);
    foreach ([
        'TOP_SECRET_URL_PW',
        'live_bearer_secret_999',
        'cHJveHk6c2VjcmV0',
        'secret_cookie_123',
        'sk_live_key_456',
        'sess_tok_789',
        'whsec_secret_000',
        'custom_key_111',
    ] as $secret) {
        expect($dumped)->not->toContain($secret);
    }

    // Also verify chained and malformed URL credential redaction.
    $chained = HttpBatchRequest::get(
        key: 'proxy',
        url: 'http://127.0.0.1:8080/proxy/https://alice:CHAINED_PW@internal.svc/v1',
    );
    expect($chained->__debugInfo()['url'])->toBe('http://127.0.0.1:8080/proxy/https://internal.svc/v1');

    // Verify #[\SensitiveParameter] attribute on $headers across constructor and static factories.
    $refClass = new ReflectionClass(HttpBatchRequest::class);
    foreach (['__construct', 'get', 'postJson'] as $methodName) {
        $params = $refClass->getMethod($methodName)->getParameters();
        $headersParam = array_values(array_filter($params, static fn (ReflectionParameter $p): bool => $p->getName() === 'headers'))[0] ?? null;
        expect($headersParam)->not->toBeNull();
        expect($headersParam->getAttributes(SensitiveParameter::class))->not->toBeEmpty();
    }

    // Verify exception stack traces with zend.exception_ignore_args=0 do not expose $headers values.
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $script = sprintf(
        'require %s; try { new %s("k", "https://example.com", "GET", ["Authorization" => "Bearer TRACE_LEAK_SECRET"], timeoutMs: -1); } catch (Throwable $e) { echo $e->getTraceAsString(); }',
        var_export($autoload, true),
        HttpBatchRequest::class,
    );
    $output = shell_exec(escapeshellarg(PHP_BINARY).' -d zend.exception_ignore_args=0 -r '.escapeshellarg($script));
    expect(is_string($output))->toBeTrue()
        ->and($output)->not->toContain('TRACE_LEAK_SECRET');
});

it('P2-1: treats Tier-3 empty-id RESPONSE_TOO_LARGE as a clean RPC rejection without tripping CircuitBreakerTransport', function (): void {
    $server = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();
        $c = stream_socket_accept($s, 5);
        if ($c) {
            fgets($c);
            fwrite($c, json_encode([
                'id' => '',
                'ok' => false,
                'error' => ['code' => 'RESPONSE_TOO_LARGE', 'message' => 'response too large'],
            ], JSON_THROW_ON_ERROR)."\n");
            fclose($c);
        }
        fclose($s);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(endpoint: $server->readyEndpoint, readTimeoutSeconds: 2.0);
        $breaker = new CircuitBreakerTransport(inner: $transport, failureThreshold: 1, cooldownSeconds: 60.0);

        $caught = null;
        try {
            $breaker->call('blob', 'huge');
        } catch (SidecarTransportException $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(SidecarTransportException::class)
            ->and($caught->context()['error_code'] ?? null)->toBe('RESPONSE_TOO_LARGE')
            ->and($caught->isTransportFailure())->toBeFalse()
            ->and($transport->__debugInfo()['connected'])->toBeFalse()
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        $server->stop();
    }
});
