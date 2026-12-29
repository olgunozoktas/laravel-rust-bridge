<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarReply;
use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Modules\SidecarModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionRegistry;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

function spawnWave46EchoServer(string $label): ProcessHelper
{
    return ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $label = $argv[1];
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($server, false) . "\n";
        flush();
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_accept($server, 0.2);
            if (! $client) {
                continue;
            }
            stream_set_timeout($client, 2);
            while (($line = fgets($client)) !== false) {
                $req = json_decode($line, true);
                if (! is_array($req)) {
                    break;
                }
                fwrite($client, json_encode([
                    'id' => $req['id'] ?? '',
                    'ok' => true,
                    'result' => [
                        'label' => $label,
                        'module' => $req['module'] ?? null,
                        'action' => $req['action'] ?? null,
                    ],
                ])."\n");
                fflush($client);
            }
            fclose($client);
        }
        fclose($server);
        PHP,
        $label,
    ]);
}

// ---------------------------------------------------------------------------
// F1 [HIGH]: Octane Sandbox SidecarTransport::class override under circuit_breaker.enabled = true
// ---------------------------------------------------------------------------

it('F1: wraps sandbox-bound SidecarTransport::class in a sandbox-scoped CircuitBreakerTransport when circuit_breaker.enabled is true', function (): void {
    $rootServer = spawnWave46EchoServer('root-default');
    $sandboxServer = spawnWave46EchoServer('tenant-inner-override');

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecar.endpoint', $rootServer->readyEndpoint);
        $rootConfig->set('rust_bridge.sidecar.circuit_breaker.enabled', true);
        $rootConfig->set('rust_bridge.sidecar.circuit_breaker.failure_threshold', 2);
        $rootConfig->set('rust_bridge.sidecar.circuit_breaker.cooldown_seconds', 10.0);

        /** @var SidecarManager $sidecars */
        $sidecars = $this->app->make(SidecarManager::class);

        // Resolve root default first so root CircuitBreakerTransport & SidecarTransport singletons exist.
        $rootDefault = $sidecars->connection('default', $this->app);
        expect($rootDefault)->toBeInstanceOf(CircuitBreakerTransport::class)
            ->and($rootDefault->call('ping', 'root', [], idempotent: true)['label'])->toBe('root-default');

        // Clone into an Octane sandbox with identical config, then bind a distinct inner SidecarTransport::class.
        $sandbox = clone $this->app;
        $sandbox->instance('config', new ConfigRepository($rootConfig->all()));
        $sandbox->forgetInstance(SidecarTransportInterface::class);
        $sandbox->forgetInstance(CircuitBreakerTransport::class);

        $tenantInner = new SidecarTransport(endpoint: $sandboxServer->readyEndpoint, persistent: true);
        $sandbox->instance(SidecarTransport::class, $tenantInner);

        $resolved1 = $sidecars->connection('default', $sandbox);
        $resolved2 = $sidecars->connection('default', $sandbox);

        // Must NOT delegate back to root; must wrap $tenantInner in a sandbox-scoped CircuitBreakerTransport and cache it.
        expect($resolved1)->toBeInstanceOf(CircuitBreakerTransport::class)
            ->and($resolved1)->not->toBe($rootDefault)
            ->and($resolved2)->toBe($resolved1)
            ->and($resolved1->call('ping', 'tenant', [], idempotent: true)['label'])->toBe('tenant-inner-override')
            ->and($rootDefault->call('ping', 'root', [], idempotent: true)['label'])->toBe('root-default');

        // Sandbox disconnect tears down the wrapped sandbox transport cleanly without disturbing root.
        $sidecars->disconnectSandbox($sandbox);
        expect($tenantInner->__debugInfo()['connected'])->toBeFalse()
            ->and($rootDefault->call('ping', 'root', [], idempotent: true)['label'])->toBe('root-default');
    } finally {
        $rootServer->stop();
        $sandboxServer->stop();
    }
});

// ---------------------------------------------------------------------------
// F2 [HIGH]: Dynamic Closure sidecarConnection in SidecarModuleDefinition & Example Providers
// ---------------------------------------------------------------------------

it('F2: resolves Closure sidecarConnection dynamically per Octane sandbox in SidecarModuleDefinition and example providers', function (): void {
    $defaultServer = spawnWave46EchoServer('default-sidecar');
    $tenantHttpServer = spawnWave46EchoServer('tenant-http-sidecar');
    $tenantFanoutServer = spawnWave46EchoServer('tenant-fanout-sidecar');

    $originalInstance = Container::getInstance();

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecar.endpoint', $defaultServer->readyEndpoint);
        $rootConfig->set('rust_bridge.sidecars.tenant_http', ['endpoint' => $tenantHttpServer->readyEndpoint]);
        $rootConfig->set('rust_bridge.sidecars.tenant_fanout', ['endpoint' => $tenantFanoutServer->readyEndpoint]);
        $rootConfig->set('rust_bridge.laravel_http.sidecar_connection', 'default');
        $rootConfig->set('rust_bridge.async_fanout.sidecar_connection', 'default');

        // Direct SidecarModuleDefinition tests: resolveSidecarConnection, resolve, diagnose, blank rejection.
        $dynamicDef = new SidecarModuleDefinition(
            name: 'dyn-mod',
            factory: static fn (Application $app, SidecarTransportInterface $transport): object => (object) [
                'transport' => $transport,
                'res' => $transport->call('dyn-mod', 'ping', [], idempotent: true),
            ],
            sidecarConnection: static fn (Application $app): string => (string) $app->make('config')->get('custom_conn', 'default'),
            package: 'tests/f2',
        );

        /** @var SidecarManager $sidecars */
        $sidecars = $this->app->make(SidecarManager::class);
        $context = new BridgeContext(
            nativeExtensions: new NativeExtensionRegistry($this->app),
            sidecars: $sidecars,
            probeSidecars: false,
        );

        $rootConfig->set('custom_conn', 'default');
        expect($dynamicDef->resolveSidecarConnection($this->app))->toBe('default')
            ->and($dynamicDef->diagnose($this->app, $context)->detail)->toBe('sidecar:default (probe skipped)')
            ->and($dynamicDef->resolve($this->app, $context)->res['label'])->toBe('default-sidecar');

        $sandbox = clone $this->app;
        $sandboxCfg = new ConfigRepository($rootConfig->all());
        $sandboxCfg->set('custom_conn', ' tenant_http ');
        $sandboxCfg->set('rust_bridge.laravel_http.sidecar_connection', 'tenant_http');
        $sandboxCfg->set('rust_bridge.async_fanout.sidecar_connection', 'tenant_fanout');
        $sandbox->instance('config', $sandboxCfg);

        expect($dynamicDef->resolveSidecarConnection($sandbox))->toBe('tenant_http')
            ->and($dynamicDef->diagnose($sandbox, $context)->detail)->toBe('sidecar:tenant_http (probe skipped)')
            ->and($dynamicDef->resolve($sandbox, $context)->res['label'])->toBe('tenant-http-sidecar');

        // Blank dynamic connection fails closed.
        $sandboxCfg->set('custom_conn', '   ');
        expect(fn () => $dynamicDef->resolveSidecarConnection($sandbox))
            ->toThrow(InvalidArgumentException::class, 'Sidecar connection name cannot be empty.');

        // Verify LaravelHttpServiceProvider and AsyncFanoutServiceProvider route per-sandbox dynamically.
        /** @var BridgeManager $bridge */
        $bridge = $this->app->make(BridgeManager::class);

        $rootHttp = $bridge->module('laravel-http', $this->app);
        $sandboxHttp = $bridge->module('laravel-http', $sandbox);
        $rootFanout = $bridge->module('async-fanout', $this->app);
        $sandboxFanout = $bridge->module('async-fanout', $sandbox);

        $extractTransport = static function (object $service): SidecarTransportInterface {
            $prop = new ReflectionProperty($service, 'transport');

            /** @var SidecarTransportInterface $t */
            $t = $prop->getValue($service);

            return $t;
        };

        expect($rootHttp)->toBeInstanceOf(ConcurrentHttpClient::class)
            ->and($sandboxHttp)->toBeInstanceOf(ConcurrentHttpClient::class)
            ->and($extractTransport($rootHttp)->call('laravel-http', 'probe', [], idempotent: true)['label'])->toBe('default-sidecar')
            ->and($extractTransport($sandboxHttp)->call('laravel-http', 'probe', [], idempotent: true)['label'])->toBe('tenant-http-sidecar')
            ->and($rootFanout)->toBeInstanceOf(ConcurrentTaskRunner::class)
            ->and($sandboxFanout)->toBeInstanceOf(ConcurrentTaskRunner::class)
            ->and($extractTransport($rootFanout)->call('async-fanout', 'probe', [], idempotent: true)['label'])->toBe('default-sidecar')
            ->and($extractTransport($sandboxFanout)->call('async-fanout', 'probe', [], idempotent: true)['label'])->toBe('tenant-fanout-sidecar');

        $sidecars->disconnectSandbox($sandbox);
    } finally {
        Container::setInstance($originalInstance);
        $defaultServer->stop();
        $tenantHttpServer->stop();
        $tenantFanoutServer->stop();
    }
});

// ---------------------------------------------------------------------------
// F4b [MEDIUM]: PHP CRLF+slash URL credential redaction while preserving prose
// ---------------------------------------------------------------------------

it('F4b: redacts CRLF+slash URL credentials in PHP HttpBatchRequest::redactUrlCredentials while preserving prose and query emails', function (): void {
    $cases = [
        "https://alice:pa\r\n/ss@example.com/v1" => 'https://example.com/v1',
        "https://alice:8080\r\n/ss@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\n/ss@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\r\nss/word@example.com/v1" => 'https://example.com/v1',
        "https://alice:p@ss\r\n/word@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\r\nss?sec@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\r\nss#sec@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\r\nss@example.com/users?email=bob@example.com" => 'https://example.com/users?email=bob@example.com',
        "http://proxy.test/go/https://alice:pa\r\n/ss@internal.svc/v1" => 'http://proxy.test/go/https://internal.svc/v1',
    ];

    foreach ($cases as $raw => $expected) {
        $redacted = HttpBatchRequest::redactUrlCredentials($raw);
        expect($redacted)->toBe($expected)
            ->and($redacted)->not->toContain('alice');
    }

    // Normal prose on a subsequent line must remain intact.
    $prose = "https://alice:foo://bar\ncontact ops@example.com";
    expect(HttpBatchRequest::redactUrlCredentials($prose))->toContain('contact ops@example.com');
});

// ---------------------------------------------------------------------------
// F4d [MEDIUM]: #[\SensitiveParameter] and SidecarReply::__debugInfo() redaction
// ---------------------------------------------------------------------------

it('F4d: annotates sensitive parameters on HttpBatchRequest and SidecarReply and redacts SidecarReply::__debugInfo()', function (): void {
    $hasSensitive = static function (string $class, string $method, string $paramName): bool {
        $ref = new ReflectionMethod($class, $method);
        foreach ($ref->getParameters() as $param) {
            if ($param->getName() === $paramName) {
                return $param->getAttributes(SensitiveParameter::class) !== [];
            }
        }

        return false;
    };

    expect($hasSensitive(HttpBatchRequest::class, '__construct', 'body'))->toBeTrue()
        ->and($hasSensitive(HttpBatchRequest::class, 'postJson', 'payload'))->toBeTrue()
        ->and($hasSensitive(SidecarReply::class, 'success', 'result'))->toBeTrue();

    $okReply = SidecarReply::success(['token' => 'SUPER_SECRET_REPLY_VALUE', 'items' => [1, 2, 3]]);
    $debugOk = $okReply->__debugInfo();
    expect($debugOk['ok'])->toBeTrue()
        ->and($debugOk['value'])->toBe('[REDACTED]')
        ->and($debugOk['error'])->toBeNull()
        ->and(print_r($okReply, true))->not->toContain('SUPER_SECRET_REPLY_VALUE')
        ->and(print_r($okReply, true))->toContain('[REDACTED]')
        ->and($okReply->result())->toBe(['token' => 'SUPER_SECRET_REPLY_VALUE', 'items' => [1, 2, 3]]);

    $err = SidecarTransportException::rpcError('demo', 'run', 'INVALID_INPUT', 'bad arg');
    $errReply = SidecarReply::failure($err);
    $debugErr = $errReply->__debugInfo();
    expect($debugErr['ok'])->toBeFalse()
        ->and($debugErr['value'])->toBeNull()
        ->and($debugErr['error'])->toBe($err);
});

// ---------------------------------------------------------------------------
// F7: SidecarManager trimmed config-key parity & Perf-3 reusable error handler
// ---------------------------------------------------------------------------

it('F7 & Perf-3: resolves whitespace-padded sidecar config keys consistently and reuses error handler across sequential and pipelined calls', function (): void {
    $server = spawnWave46EchoServer('padded-billing');

    try {
        /** @var ConfigRepository $config */
        $config = $this->app->make('config');
        $config->set('rust_bridge.sidecars', [
            ' billing ' => [
                'endpoint' => $server->readyEndpoint,
                'persistent' => true,
            ],
        ]);

        /** @var SidecarManager $sidecars */
        $sidecars = $this->app->make(SidecarManager::class);

        $probed = $sidecars->probeNamedConnections(probeLive: false);
        expect($probed)->toHaveKey('billing')
            ->and($probed['billing']['endpoint'])->toBe($server->readyEndpoint);

        $transport = $sidecars->connection('billing', $this->app);
        // Multiple sequential and pipelined calls exercise the reusable static error handler closure cleanly.
        for ($i = 0; $i < 5; $i++) {
            expect($transport->call('billing', 'ping', ['i' => $i], idempotent: true)['label'])->toBe('padded-billing');
        }

        $replies = $transport->callMany([
            new SidecarCall('billing', 'a', ['n' => 1]),
            new SidecarCall('billing', 'b', ['n' => 2]),
        ], idempotent: true);

        expect($replies)->toHaveCount(2)
            ->and($replies[0]->result()['label'])->toBe('padded-billing')
            ->and($replies[1]->result()['label'])->toBe('padded-billing');

        // Matching sandbox with whitespace-padded config key delegates cleanly to root.
        $sandbox = clone $this->app;
        $sandbox->instance('config', new ConfigRepository($config->all()));
        expect($sidecars->connection('billing', $sandbox))->toBe($transport);
    } finally {
        $server->stop();
    }
});
