<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

function spawnWave45EchoServer(string $tenant): ProcessHelper
{
    return ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $tenant = $argv[1];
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
                        'tenant' => $tenant,
                        'token_seen' => $req['auth_token'] ?? null,
                    ],
                ])."\n");
                fflush($client);
            }
            fclose($client);
        }
        fclose($server);
        PHP,
        $tenant,
    ]);
}

// ---------------------------------------------------------------------------
// Finding 1 (P1-1): Octane cross-tenant auto-resolution via Container::getInstance()
// ---------------------------------------------------------------------------

it('P1-1: auto-resolves active Octane sandbox via Container::getInstance() in BridgeManager::module(), BridgeManager::sidecar(), and SidecarManager::connection()', function (): void {
    $rootServer = spawnWave45EchoServer('root');
    $tenantAServer = spawnWave45EchoServer('tenant-a');
    $tenantBServer = spawnWave45EchoServer('tenant-b');

    $originalInstance = Container::getInstance();

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecar.endpoint', $rootServer->readyEndpoint);
        $rootConfig->set('rust_bridge.sidecar.auth_token', 'root-token');
        $rootConfig->set('rust_bridge.sidecars.payments', [
            'endpoint' => $rootServer->readyEndpoint,
            'auth_token' => 'root-payments-token',
            'persistent' => true,
        ]);
        $rootConfig->set('tenant_label', 'root');

        /** @var BridgeManager $bridge */
        $bridge = $this->app->make(BridgeManager::class);
        /** @var SidecarManager $sidecars */
        $sidecars = $this->app->make(SidecarManager::class);

        $bridge->registerModule(new class implements RustModuleDefinition
        {
            public function name(): string
            {
                return 'wave45-tenant-mod';
            }

            public function transport(): string
            {
                return 'sidecar';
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
                return (object) [
                    'tenant' => $app->make('config')->get('tenant_label'),
                    'transport' => $context->sidecars->connection('payments', $app),
                ];
            }

            public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
            {
                return new ModuleDiagnostic('wave45-tenant-mod', 'sidecar', 'tests', null, 'ready', 'ok');
            }
        });

        // Warm root cache first.
        $rootMod = RustBridge::module('wave45-tenant-mod');
        $rootSidecar = RustBridge::sidecar('payments');
        expect($rootMod->tenant)->toBe('root')
            ->and($rootSidecar->call('payments', 'ping'))->toBe(['tenant' => 'root', 'token_seen' => 'root-payments-token']);

        // Create two tenant sandboxes and switch active Container::getInstance() like Octane does.
        $sandboxA = clone $this->app;
        $configA = new ConfigRepository($rootConfig->all());
        $configA->set('tenant_label', 'tenant-a');
        $configA->set('rust_bridge.sidecars.payments', [
            'endpoint' => $tenantAServer->readyEndpoint,
            'auth_token' => 'tenant-a-token',
            'persistent' => true,
        ]);
        $sandboxA->instance('config', $configA);

        $sandboxB = clone $this->app;
        $configB = new ConfigRepository($rootConfig->all());
        $configB->set('tenant_label', 'tenant-b');
        $configB->set('rust_bridge.sidecars.payments', [
            'endpoint' => $tenantBServer->readyEndpoint,
            'auth_token' => 'tenant-b-token',
            'persistent' => true,
        ]);
        $sandboxB->instance('config', $configB);

        // Tenant A request (calling module(), sidecar(), connection() WITHOUT passing $app):
        Container::setInstance($sandboxA);
        $modA = RustBridge::module('wave45-tenant-mod');
        $sidecarA = RustBridge::sidecar('payments');
        $connA = $sidecars->connection('payments');

        expect($modA->tenant)->toBe('tenant-a')
            ->and($modA)->not->toBe($rootMod)
            ->and($sidecarA)->toBe($connA)
            ->and($sidecarA)->not->toBe($rootSidecar)
            ->and($sidecarA->call('payments', 'ping'))->toBe(['tenant' => 'tenant-a', 'token_seen' => 'tenant-a-token']);

        // Tenant B request:
        Container::setInstance($sandboxB);
        $modB = $bridge->module('wave45-tenant-mod');
        $sidecarB = $bridge->sidecar('payments');

        expect($modB->tenant)->toBe('tenant-b')
            ->and($sidecarB)->not->toBe($sidecarA)
            ->and($sidecarB)->not->toBe($rootSidecar)
            ->and($sidecarB->call('payments', 'ping'))->toBe(['tenant' => 'tenant-b', 'token_seen' => 'tenant-b-token']);

        // Restore root container — root memoized module and transport remain completely unpoisoned!
        Container::setInstance($originalInstance);
        expect(RustBridge::module('wave45-tenant-mod'))->toBe($rootMod)
            ->and(RustBridge::sidecar('payments'))->toBe($rootSidecar)
            ->and($sidecars->connection('payments'))->toBe($rootSidecar);

        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxA]]);
        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxB]]);
        expect($sidecarA->__debugInfo()['connected'])->toBeFalse()
            ->and($sidecarB->__debugInfo()['connected'])->toBeFalse()
            ->and($rootSidecar->__debugInfo()['connected'])->toBeTrue();

        $sidecars->disconnectAll();
    } finally {
        Container::setInstance($originalInstance);
        $rootServer->stop();
        $tenantAServer->stop();
        $tenantBServer->stop();
    }
});

// ---------------------------------------------------------------------------
// Finding 2 (P1-2): Octane sandbox fail-closed when revoking boot-registered named sidecar
// ---------------------------------------------------------------------------

it('P1-2: fails closed when an Octane sandbox revokes a boot-registered named sidecar', function (): void {
    /** @var ConfigRepository $rootConfig */
    $rootConfig = $this->app->make('config');
    $rootConfig->set('rust_bridge.sidecars', [
        'payments' => ['endpoint' => 'tcp://127.0.0.1:7001'],
    ]);

    $manager = new SidecarManager($this->app);
    $manager->register('payments', new SidecarEndpointConfig('tcp://127.0.0.1:7999'));
    $manager->register('boot_only', new SidecarEndpointConfig('tcp://127.0.0.1:7998'));

    // Unmodified sandbox still inherits both boot-registered connections.
    $unmodified = clone $this->app;
    $unmodified->instance('config', new ConfigRepository($rootConfig->all()));
    expect($manager->connection('payments', $unmodified))->toBe($manager->connection('payments', $this->app))
        ->and($manager->connection('boot_only', $unmodified))->toBe($manager->connection('boot_only', $this->app));

    // Sandbox removing `payments` (set to [] or null) MUST fail closed instead of falling back to registeredConfigs.
    $revokedEmpty = clone $this->app;
    $revokedEmptyCfg = new ConfigRepository($rootConfig->all());
    $revokedEmptyCfg->set('rust_bridge.sidecars', []);
    $revokedEmpty->instance('config', $revokedEmptyCfg);

    expect(fn () => $manager->connection('payments', $revokedEmpty))
        ->toThrow(InvalidArgumentException::class, 'Sidecar connection "payments" is not registered.');

    $revokedNull = clone $this->app;
    $revokedNullCfg = new ConfigRepository($rootConfig->all());
    $revokedNullCfg->set('rust_bridge.sidecars.payments', null);
    $revokedNull->instance('config', $revokedNullCfg);

    expect(fn () => $manager->connection('payments', $revokedNull))
        ->toThrow(InvalidArgumentException::class, 'Sidecar connection "payments" is not registered.');

    // Sandbox revoking a boot-only sidecar (rootRaw === null) by setting non-array `false` MUST also fail closed.
    $revokedBootOnly = clone $this->app;
    $revokedBootOnlyCfg = new ConfigRepository($rootConfig->all());
    $revokedBootOnlyCfg->set('rust_bridge.sidecars.boot_only', false);
    $revokedBootOnly->instance('config', $revokedBootOnlyCfg);

    expect(fn () => $manager->connection('boot_only', $revokedBootOnly))
        ->toThrow(InvalidArgumentException::class, 'Sidecar connection "boot_only" is not registered.');

    $manager->disconnectAll();
});

// ---------------------------------------------------------------------------
// Finding 3 (P1-3): Octane socket cleanup & root singleton bleed prevention
// ---------------------------------------------------------------------------

it('P1-3: prevents root singleton bleed on SidecarTransport, CircuitBreakerTransport, and ImageInputValidator, and disconnects+forgets sandbox transports on termination', function (): void {
    $rootServer = spawnWave45EchoServer('root-singleton');
    $tenantServer = spawnWave45EchoServer('tenant-singleton');

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecar.endpoint', $rootServer->readyEndpoint);
        $rootConfig->set('rust_bridge.sidecar.auth_token', 'root-secret');
        $rootConfig->set('rust_bridge.sidecar.persistent', true);
        $rootConfig->set('rust_bridge.image_variants.limits.max_input_bytes', 2_000_000);

        // Warm root singletons BEFORE cloning Octane sandbox.
        /** @var SidecarTransport $rootTransport */
        $rootTransport = $this->app->make(SidecarTransport::class);
        /** @var CircuitBreakerTransport $rootBreaker */
        $rootBreaker = $this->app->make(CircuitBreakerTransport::class);
        $rootValidator = $this->app->make(ImageInputValidator::class);
        $rootGd = $this->app->make(GdImageVariantGenerator::class);

        expect($rootTransport->call('system', 'ping'))->toBe(['tenant' => 'root-singleton', 'token_seen' => 'root-secret'])
            ->and($rootTransport->__debugInfo()['connected'])->toBeTrue()
            ->and($rootValidator->maxInputBytes)->toBe(2_000_000);

        // Clone sandbox (simulating Octane RequestReceived) and override config.
        $sandbox = clone $this->app;
        event('Laravel\Octane\Events\RequestReceived', [(object) ['app' => $this->app, 'sandbox' => $sandbox]]);

        $sandboxConfig = new ConfigRepository($rootConfig->all());
        $sandboxConfig->set('rust_bridge.sidecar.endpoint', $tenantServer->readyEndpoint);
        $sandboxConfig->set('rust_bridge.sidecar.auth_token', 'tenant-secret');
        $sandboxConfig->set('rust_bridge.image_variants.limits.max_input_bytes', 512_000);
        $sandbox->instance('config', $sandboxConfig);

        // 1. Concrete SidecarTransport & CircuitBreakerTransport must NOT bleed root singletons.
        /** @var SidecarTransport $sandboxTransport */
        $sandboxTransport = $sandbox->make(SidecarTransport::class);
        /** @var CircuitBreakerTransport $sandboxBreaker */
        $sandboxBreaker = $sandbox->make(CircuitBreakerTransport::class);

        expect($sandboxTransport)->not->toBe($rootTransport)
            ->and($sandboxBreaker)->not->toBe($rootBreaker)
            ->and($sandboxTransport->call('system', 'ping'))->toBe(['tenant' => 'tenant-singleton', 'token_seen' => 'tenant-secret'])
            ->and($sandboxTransport->__debugInfo()['connected'])->toBeTrue();

        // 2. SidecarTransportInterface resolves sandbox's distinct concrete transport instead of opening a duplicate.
        expect($sandbox->make(SidecarTransportInterface::class))->toBe($sandboxTransport);

        // 3. ImageInputValidator & GdImageVariantGenerator reflect sandbox limits even without RequestReceived.
        $sandboxValidator = $sandbox->make(ImageInputValidator::class);
        $sandboxGd = $sandbox->make(GdImageVariantGenerator::class);
        expect($sandboxValidator->maxInputBytes)->toBe(512_000)
            ->and($sandboxGd)->not->toBe($rootGd);

        // 4. Custom sandbox-bound SidecarPipelineInterface instance is also disconnected & forgotten on RequestTerminated.
        $customDisconnected = false;
        $customPipeline = new class($customDisconnected) implements SidecarPipelineInterface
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
        $sandbox->instance(SidecarPipelineInterface::class, $customPipeline);

        event('Laravel\Octane\Events\RequestTerminated', [(object) ['app' => $this->app, 'sandbox' => $sandbox]]);

        expect($sandboxTransport->__debugInfo()['connected'])->toBeFalse()
            ->and($customDisconnected)->toBeTrue()
            ->and(\Olgun\RustBridge\Support\ContainerInspector::sharedInstance($sandbox, SidecarTransport::class))->toBeNull()
            ->and(\Olgun\RustBridge\Support\ContainerInspector::sharedInstance($sandbox, CircuitBreakerTransport::class))->toBeNull()
            ->and(\Olgun\RustBridge\Support\ContainerInspector::sharedInstance($sandbox, SidecarPipelineInterface::class))->toBeNull()
            ->and($rootTransport->__debugInfo()['connected'])->toBeTrue();

        // 5. Unmodified matching sandbox after RequestReceived STILL shares root's persistent transport & breaker.
        $matchingSandbox = clone $this->app;
        event('Laravel\Octane\Events\TaskReceived', [(object) ['app' => $this->app, 'sandbox' => $matchingSandbox]]);
        $matchingSandbox->instance('config', new ConfigRepository($rootConfig->all()));

        expect($matchingSandbox->make(SidecarTransport::class))->toBe($rootTransport)
            ->and($matchingSandbox->make(CircuitBreakerTransport::class))->toBe($rootBreaker);

        event('Laravel\Octane\Events\TaskTerminated', [(object) ['app' => $this->app, 'sandbox' => $matchingSandbox]]);
        expect($rootTransport->__debugInfo()['connected'])->toBeTrue();

        event('Laravel\Octane\Events\WorkerStopping');
        expect($rootTransport->__debugInfo()['connected'])->toBeFalse();
    } finally {
        $rootServer->stop();
        $tenantServer->stop();
    }
});

// ---------------------------------------------------------------------------
// Finding 5 (P1-5): URL ASCII control-char rejection & CRLF credential redaction
// ---------------------------------------------------------------------------

it('P1-5: rejects ASCII control characters in HttpBatchRequest URLs and redacts CR/LF/NUL-split URL credentials', function (): void {
    foreach ([
        "https://api.example.com/v1\r\nX-Injected: 1",
        "https://api.example.com/v1\nline2",
        "https://api.example.com/v1\rline2",
        "https://api.example.com/v1\0nul",
        "https://api.example.com/\ttab",
        "https://api.example.com/\x1fctrl",
        "https://api.example.com/\x7fdel",
        "https://alice:pa\r\nss@example.com/v1",
    ] as $badUrl) {
        expect(fn () => HttpBatchRequest::get('k', $badUrl))
            ->toThrow(InvalidArgumentException::class, 'URL contains invalid control characters.');
    }

    $cases = [
        "https://alice:pa\r\nss@example.com/v1" => 'https://example.com/v1',
        "https://alice:8080\r\npw@example.com/v1" => 'https://example.com/v1',
        "https://alice\n:secret@example.com/v1" => 'https://example.com/v1',
        "https://secret_tok\r\nen@example.com/v1" => 'https://example.com/v1',
        "https://alice:p@ss\r\nword@example.com/v1" => 'https://example.com/v1',
        "https://alice:foo://b\r\nar@badhost/v1" => 'https://badhost/v1',
        "https://alice:pa\0ss@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\r\nss@proxy.test/go/https://bob:pw2\r\n@internal.svc/v1" => 'https://proxy.test/go/https://internal.svc/v1',
    ];

    foreach ($cases as $raw => $expected) {
        $redacted = HttpBatchRequest::redactUrlCredentials($raw);
        expect($redacted)->toBe($expected, "Failed for raw URL: {$raw}")
            ->and($redacted)->not->toContain('alice')
            ->and($redacted)->not->toContain('secret_tok')
            ->and($redacted)->not->toContain('pw2');

        $res = HttpBatchResponse::fromPayload([
            'key' => 'k',
            'ok' => false,
            'url' => $raw,
            'headers' => [],
            'error_message' => "upstream failed for {$raw}",
        ]);
        $debug = $res->__debugInfo();
        expect($debug['url'])->toBe($expected)
            ->and($debug['errorMessage'])->toBe("upstream failed for {$expected}")
            ->and($debug['errorMessage'])->not->toContain('alice');
    }

    // Multiline prose boundary and query-string `@` stay intact.
    $multiline = "https://alice:foo://bar\ncontact ops@example.com";
    expect(HttpBatchRequest::redactUrlCredentials($multiline))->toContain('contact ops@example.com');
    expect(HttpBatchRequest::redactUrlCredentials('https://api.example.com/v1?email=bob@example.com'))
        ->toBe('https://api.example.com/v1?email=bob@example.com');
});

// ---------------------------------------------------------------------------
// Finding 8 (P2-3): #[\SensitiveParameter] on decodeReply($rawLine) & SidecarCall::__debugInfo()
// ---------------------------------------------------------------------------

it('P2-3: annotates SidecarTransport::decodeReply($rawLine) with #[\SensitiveParameter] and redacts SidecarCall::$payload in __debugInfo()', function (): void {
    $param = new ReflectionParameter([SidecarTransport::class, 'decodeReply'], 'rawLine');
    expect($param->getAttributes(SensitiveParameter::class))->not->toBeEmpty();

    $call = new SidecarCall('payments', 'charge', ['api_key' => 'sk_live_topsecret', 'amount' => 100]);
    $debug = $call->__debugInfo();

    expect($debug)->toBe([
        'module' => 'payments',
        'action' => 'charge',
        'payload' => '[REDACTED]',
    ])
        ->and(var_export($debug, true))->not->toContain('sk_live_topsecret');
});
