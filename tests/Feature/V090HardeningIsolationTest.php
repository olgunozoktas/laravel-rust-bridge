<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

it('P0-2: isolates Octane sandbox named sidecar configs and transports without poisoning root or peer tenants', function (): void {
    // Spin up 3 tiny independent NDJSON servers returning distinct tenant identities.
    $spawnTenantServer = static fn (string $tenant): ProcessHelper => ProcessHelper::startAndWaitReady([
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

    $rootServer = $spawnTenantServer('root');
    $tenantAServer = $spawnTenantServer('tenant-a');
    $tenantBServer = $spawnTenantServer('tenant-b');

    try {
        /** @var ConfigRepository $rootConfig */
        $rootConfig = $this->app->make('config');
        $rootConfig->set('rust_bridge.sidecars.billing', [
            'endpoint' => $rootServer->readyEndpoint,
            'auth_token' => 'root-secret',
            'persistent' => true,
        ]);

        // Clone two Octane-style request sandboxes with isolated ConfigRepository instances.
        $sandboxA = clone $this->app;
        $sandboxAConfig = new ConfigRepository($rootConfig->all());
        $sandboxAConfig->set('rust_bridge.sidecars.billing', [
            'endpoint' => $tenantAServer->readyEndpoint,
            'auth_token' => 'tenant-a-secret',
            'persistent' => true,
        ]);
        $sandboxA->instance('config', $sandboxAConfig);

        $sandboxB = clone $this->app;
        $sandboxBConfig = new ConfigRepository($rootConfig->all());
        $sandboxBConfig->set('rust_bridge.sidecars.billing', [
            'endpoint' => $tenantBServer->readyEndpoint,
            'auth_token' => 'tenant-b-secret',
            'persistent' => true,
        ]);
        $sandboxB->instance('config', $sandboxBConfig);

        // Sandbox C intentionally removes `billing` from its config to prove root $this->configs is NOT leaked.
        $sandboxC = clone $this->app;
        $sandboxCConfig = new ConfigRepository($rootConfig->all());
        $sandboxCConfig->set('rust_bridge.sidecars', []);
        $sandboxC->instance('config', $sandboxCConfig);

        /** @var SidecarManager $manager */
        $manager = $this->app->make(SidecarManager::class);

        // 1. Sandbox A resolves BEFORE root — must NOT poison root or Sandbox B!
        $transportA = $manager->connection('billing', $sandboxA);
        $replyA = $transportA->call('billing', 'whoami');
        expect($replyA)->toBe(['tenant' => 'tenant-a', 'token_seen' => 'tenant-a-secret']);

        // 2. Sandbox B resolves its own isolated tenant-b endpoint (never poisoned by Sandbox A!).
        $transportB = $manager->connection('billing', $sandboxB);
        $replyB = $transportB->call('billing', 'whoami');
        expect($replyB)->toBe(['tenant' => 'tenant-b', 'token_seen' => 'tenant-b-secret'])
            ->and($transportB)->not->toBe($transportA);

        // 3. Root resolves its own endpoint (never poisoned by Sandbox A or B!).
        $transportRoot = $manager->connection('billing');
        $replyRoot = $transportRoot->call('billing', 'whoami');
        expect($replyRoot)->toBe(['tenant' => 'root', 'token_seen' => 'root-secret'])
            ->and($transportRoot)->not->toBe($transportA)
            ->and($transportRoot)->not->toBe($transportB);

        // 4. Sandbox C has no `billing` config — must fail closed instead of reading root's cached $this->configs['billing'].
        expect(fn () => $manager->connection('billing', $sandboxC))
            ->toThrow(InvalidArgumentException::class, 'Sidecar connection "billing" is not registered.');

        // 5. Same sandbox reuses its own transport within the same request.
        expect($manager->connection('billing', $sandboxA))->toBe($transportA);

        // 6. Octane RequestTerminated for Sandbox A disconnects ONLY Sandbox A while keeping Root and Sandbox B connected.
        expect($transportA->__debugInfo()['connected'])->toBeTrue()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue()
            ->and($transportRoot->__debugInfo()['connected'])->toBeTrue();

        event('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxA]]);

        expect($transportA->__debugInfo()['connected'])->toBeFalse()
            ->and($transportB->__debugInfo()['connected'])->toBeTrue()
            ->and($transportRoot->__debugInfo()['connected'])->toBeTrue();

        // 7. BridgeManager::flushResolvedModules() with no sandbox disconnects remaining sandboxes while keeping root alive.
        /** @var BridgeManager $bridge */
        $bridge = $this->app->make(BridgeManager::class);
        $bridge->flushResolvedModules();

        expect($transportB->__debugInfo()['connected'])->toBeFalse()
            ->and($transportRoot->__debugInfo()['connected'])->toBeTrue();

        // 8. disconnectAll() disconnects root transport too.
        $manager->disconnectAll();
        expect($transportRoot->__debugInfo()['connected'])->toBeFalse();
    } finally {
        $rootServer->stop();
        $tenantAServer->stop();
        $tenantBServer->stop();
    }
});

it('P0-3: redacts auth_token in SidecarEndpointConfig::fromArray() stack traces and json_encode()', function (): void {
    // 1. Static reflection check for #[SensitiveParameter] on SidecarEndpointConfig::fromArray($config).
    $param = new ReflectionParameter([SidecarEndpointConfig::class, 'fromArray'], 'config');
    expect($param->getAttributes(SensitiveParameter::class))->not->toBeEmpty();

    // 2. JsonSerializable redacts non-null authToken and preserves null when absent.
    $secret = 'v090-endpoint-super-secret-xyz123';
    $withToken = SidecarEndpointConfig::fromArray([
        'endpoint' => 'tcp://127.0.0.1:7878',
        'auth_token' => $secret,
    ]);
    $jsonWith = json_encode($withToken, JSON_THROW_ON_ERROR);
    expect($jsonWith)->not->toContain($secret)
        ->and(json_decode($jsonWith, true, 512, JSON_THROW_ON_ERROR)['authToken'])->toBe('[REDACTED]');

    $withoutToken = SidecarEndpointConfig::fromArray([
        'endpoint' => 'tcp://127.0.0.1:7878',
    ]);
    $jsonWithout = json_encode($withoutToken, JSON_THROW_ON_ERROR);
    expect(json_decode($jsonWithout, true, 512, JSON_THROW_ON_ERROR)['authToken'])->toBeNull();

    // 3. Subprocess with zend.exception_ignore_args=0 verifies fromArray() stack trace redacts $config.
    $autoload = __DIR__.'/../../vendor/autoload.php';
    $script = sprintf(
        <<<'PHP'
        require %s;
        $secret = %s;
        try {
            \Olgun\RustBridge\Data\SidecarEndpointConfig::fromArray([
                'endpoint' => '',
                'auth_token' => $secret,
            ]);
            exit(2);
        } catch (\InvalidArgumentException $e) {
            $traceStr = $e->getTraceAsString();
            $traceJson = json_encode($e->getTrace());
            if (str_contains($traceStr, $secret) || str_contains((string) $traceJson, $secret)) {
                fwrite(STDERR, "LEAKED_SECRET\n");
                exit(3);
            }
            $sawSensitive = false;
            foreach ($e->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $arg) {
                    if ($arg instanceof \SensitiveParameterValue) {
                        $sawSensitive = true;
                    }
                }
            }
            if (! $sawSensitive) {
                fwrite(STDERR, "MISSING_SENSITIVE_VALUE\n");
                exit(4);
            }
            echo "REDACTED_OK\n";
        }
        PHP,
        var_export($autoload, true),
        var_export($secret, true),
    );

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-r', $script], $descriptors, $pipes);
    expect($proc)->not->toBeFalse();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    expect($exitCode)->toBe(0, "stderr: {$stderr}")
        ->and(trim((string) $stdout))->toBe('REDACTED_OK');
});

it('P1-1: STREAM_PEEK probe reuses healthy sockets and cleanly reconnects on peer FIN, RST, and trailing bytes without tripping circuit breaker', function (): void {
    // Server script:
    // - Conn 1: answers call 1, answers call 2 on SAME socket (proving reuse!), then closes (FIN)
    // - Conn 2: answers call 3, immediately pushes unsolicited trailing garbage bytes
    // - Conn 3: answers call 4 cleanly
    $proc = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($s, false) . "\n";
        flush();

        // Connection 1: serve 2 calls on the same socket, then FIN.
        $c1 = stream_socket_accept($s, 5);
        for ($i = 1; $i <= 2; $i++) {
            $req = json_decode((string) fgets($c1), true);
            fwrite($c1, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['conn' => 1, 'seq' => $i]])."\n");
        }
        fclose($c1);

        // Connection 2: serve 1 call + push unsolicited trailing bytes while idle.
        $c2 = stream_socket_accept($s, 5);
        $req = json_decode((string) fgets($c2), true);
        fwrite($c2, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['conn' => 2, 'seq' => 3]])."\n");
        fwrite($c2, "TRAILING_GARBAGE");
        fflush($c2);

        // Connection 3: serve 1 call cleanly.
        $c3 = stream_socket_accept($s, 5);
        $req = json_decode((string) fgets($c3), true);
        fwrite($c3, json_encode(['id' => $req['id'], 'ok' => true, 'result' => ['conn' => 3, 'seq' => 4]])."\n");
        fclose($c3);
        fclose($c2);
        fclose($s);
        PHP,
    ]);

    try {
        $inner = new SidecarTransport(endpoint: $proc->readyEndpoint, readTimeoutSeconds: 2.0, persistent: true);
        $breaker = new CircuitBreakerTransport(inner: $inner, failureThreshold: 1, cooldownSeconds: 10.0);

        // Call 1 + Call 2 (non-idempotent POST) reuse Connection 1 cleanly.
        expect($breaker->call('orders', 'create', [], idempotent: false))->toBe(['conn' => 1, 'seq' => 1]);
        expect($breaker->call('orders', 'create', [], idempotent: false))->toBe(['conn' => 1, 'seq' => 2]);

        // Wait briefly for peer FIN on Connection 1, then Call 3 (non-idempotent!) reconnects cleanly via STREAM_PEEK!
        usleep(40_000);
        expect($breaker->call('orders', 'create', [], idempotent: false))->toBe(['conn' => 2, 'seq' => 3]);

        // Wait briefly for unsolicited trailing bytes on Connection 2, then Call 4 reconnects cleanly!
        usleep(40_000);
        expect($breaker->call('orders', 'create', [], idempotent: false))->toBe(['conn' => 3, 'seq' => 4]);

        // Circuit breaker stayed CLOSED throughout!
        expect($breaker->isOpen())->toBeFalse();
    } finally {
        $proc->stop();
    }
});

it('P2-3 & P1-1: matches errno=4 EINTR warnings, detects FD_SETSIZE, and fast-fails PipelinedExchange on aborted writes', function (): void {
    expect(PipelinedExchange::isInterruptedSystemCall('fwrite(): Send of 64 bytes failed with errno=4 Interrupted system call'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('fwrite(): Failed with errno=4 (localized)'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('stream_select(): Unable to select [4]'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('read failed: EINTR'))->toBeTrue()
        ->and(PipelinedExchange::isInterruptedSystemCall('fwrite(): Failed with errno=40'))->toBeFalse()
        ->and(PipelinedExchange::isInterruptedSystemCall('fwrite(): Failed with errno=42'))->toBeFalse()
        ->and(PipelinedExchange::isFdSetSizeError('stream_select(): You MUST recompile PHP with a larger value of FD_SETSIZE'))->toBeTrue()
        ->and(PipelinedExchange::isFdSetSizeError('stream_select(): Unable to select [4]'))->toBeFalse();

    // Fast-fail on aborted writes: close peer immediately so write fails; PipelinedExchange must stop with 'closed'
    // in milliseconds rather than waiting for the 5.0s timeout.
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    [$client, $server] = $pair;
    fclose($server);

    try {
        $start = hrtime(true);
        $result = PipelinedExchange::run(
            $client,
            [
                '{"id":"r1","module":"system","action":"health"}'."\n",
                '{"id":"r2","module":"system","action":"health"}'."\n",
            ],
            4096,
            5.0,
        );
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        expect($result['stop'])->toBe('closed')
            ->and($result['clean'])->toBeFalse()
            ->and($elapsedMs)->toBeLessThan(1_000.0);
    } finally {
        fclose($client);
    }
});

it('P2-4: normalizes trim($name) consistently across SidecarManager::register(), connection(), and resolveConfig()', function (): void {
    $manager = new SidecarManager($this->app);
    $cfg = new SidecarEndpointConfig(endpoint: 'tcp://127.0.0.1:7899');

    $manager->register('  analytics  ', $cfg);

    $t1 = $manager->connection('analytics');
    $t2 = $manager->connection('  analytics  ');

    expect($t1)->toBe($t2)
        ->and(fn () => $manager->connection('   '))->toThrow(InvalidArgumentException::class);
});
