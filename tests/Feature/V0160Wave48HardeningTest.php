<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Support\ContainerInspector;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

// ---------------------------------------------------------------------------
// #2 [HIGH Security]: PHP HttpBatchRequest::redactUrlCredentials() parity with Rust policy.rs
// ---------------------------------------------------------------------------

it('Wave48 #2: redacts whitespace-after-port and space-before-LF URL credential bypasses while preserving prose and query emails', function (): void {
    $bypasses = [
        // 1. Whitespace-after-port parse_url() leniency
        'https://alice:8080 pw@example.com/v1' => 'https://example.com/v1',
        // 2. Whitespace + leading slash after port
        'https://alice:8080 /secret@example.com/v1' => 'https://example.com/v1',
        // 3. Space-split username/token before @
        'https://secret_tok en@example.com/v1' => 'https://example.com/v1',
        // 4. Space before CRLF continuation
        "https://alice:pa \r\nss@example.com/v1" => 'https://example.com/v1',
        // 5. Space before LF after numeric port
        "https://alice:8080 \nss@example.com/v1" => 'https://example.com/v1',
        // Additional control-char & chained variants
        "https://alice:pa\0ss@example.com/v1" => 'https://example.com/v1',
        "https://alice:pa\tss@example.com/v1" => 'https://example.com/v1',
        "https://alice:p@ss \r\nword@example.com/v1" => 'https://example.com/v1',
        'http://proxy.test/go/https://alice:8080 pw@internal.svc/v1' => 'http://proxy.test/go/https://internal.svc/v1',
        'failed on https://alice:8080 pw@example.com/v1 (contact ops@example.com)' => 'failed on https://example.com/v1 (contact ops@example.com)',
    ];

    foreach ($bypasses as $raw => $expected) {
        $redacted = HttpBatchRequest::redactUrlCredentials($raw);
        expect($redacted)->toBe($expected)
            ->and($redacted)->not->toContain('alice')
            ->and($redacted)->not->toContain('secret_tok');
    }

    // Clean URLs with trailing same-line email, query email, or multiline prose remain intact.
    $cleanWithEmail = 'failed on https://api.example.com/v1 (contact ops@example.com)';
    expect(HttpBatchRequest::redactUrlCredentials($cleanWithEmail))->toBe($cleanWithEmail);

    $queryEmail = 'https://api.example.com/v1?email=bob@example.com';
    expect(HttpBatchRequest::redactUrlCredentials($queryEmail))->toBe($queryEmail);

    $multilineProse = "https://alice:foo://bar\ncontact ops@example.com";
    expect(HttpBatchRequest::redactUrlCredentials($multilineProse))->toContain('contact ops@example.com');
});

// ---------------------------------------------------------------------------
// #3 [HIGH Security / Octane]: Lazy singleton()/bind()/extend() sandbox override isolation
// ---------------------------------------------------------------------------

it('Wave48 #3: ContainerInspector::hasDistinctBinding() detects lazy singleton/bind/extend overrides without invoking closures', function (): void {
    $root = $this->app;
    $sandbox = clone $root;

    // Identical cloned container has no distinct bindings.
    expect(ContainerInspector::hasDistinctBinding($root, $root, SidecarTransport::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctBinding($sandbox, $root, SidecarTransport::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctBinding($sandbox, $root, SidecarTransportInterface::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctBinding($sandbox, $root, CircuitBreakerTransport::class))->toBeFalse();

    $invoked = 0;
    $sandbox->singleton(SidecarTransportInterface::class, static function () use (&$invoked): SidecarTransportInterface {
        $invoked++;

        return new RecordingTransport();
    });

    expect(ContainerInspector::hasDistinctBinding($sandbox, $root, SidecarTransportInterface::class))->toBeTrue()
        ->and($invoked)->toBe(0, 'hasDistinctBinding() must never instantiate lazy closures')
        ->and(ContainerInspector::sharedInstance($sandbox, SidecarTransportInterface::class))->toBeNull();

    $sandboxBind = clone $root;
    $sandboxBind->bind(SidecarTransport::class, static function () use (&$invoked): SidecarTransport {
        $invoked++;

        return new SidecarTransport('tcp://127.0.0.1:19999');
    });

    expect(ContainerInspector::hasDistinctBinding($sandboxBind, $root, SidecarTransport::class))->toBeTrue()
        ->and($invoked)->toBe(0);

    $sandboxExtend = clone $root;
    $sandboxExtend->extend(SidecarTransport::class, static function (SidecarTransport $service) use (&$invoked): SidecarTransport {
        $invoked++;

        return $service;
    });

    expect(ContainerInspector::hasDistinctBinding($sandboxExtend, $root, SidecarTransport::class))->toBeTrue()
        ->and($invoked)->toBe(0);
});

it('Wave48 #3: SidecarManager and RustBridgeServiceProvider isolate Octane lazy singleton() and bind() overrides without delegating to root', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', true);

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);
    $rootDefault = $manager->connection('default', $root);

    // 1. Lazy singleton() override on SidecarTransportInterface::class on an Octane sandbox.
    $sandboxInterface = clone $root;
    $tenantInterfaceTransport = new RecordingTransport();
    $interfaceFactoryCalls = 0;
    $sandboxInterface->singleton(SidecarTransportInterface::class, static function () use ($tenantInterfaceTransport, &$interfaceFactoryCalls): SidecarTransportInterface {
        $interfaceFactoryCalls++;

        return $tenantInterfaceTransport;
    });

    $resolvedInterface = $manager->connection('default', $sandboxInterface);
    expect($resolvedInterface)->toBe($tenantInterfaceTransport)
        ->and($resolvedInterface)->not->toBe($rootDefault)
        ->and($interfaceFactoryCalls)->toBe(1);

    // Second call in same sandbox hits sharedInstance without re-invoking factory.
    expect($manager->connection('default', $sandboxInterface))->toBe($tenantInterfaceTransport)
        ->and($interfaceFactoryCalls)->toBe(1);

    // 2. Lazy bind() (non-shared) override on SidecarTransportInterface::class is honored, cached per sandbox, and disconnected on RequestTerminated.
    $sandboxBind = clone $root;
    $tenantBindTransport = new class implements SidecarTransportInterface
    {
        public int $disconnectCount = 0;

        public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
        {
            return ['status' => 'ok', 'tenant' => 'bind'];
        }

        public function disconnect(): void
        {
            $this->disconnectCount++;
        }
    };
    $bindFactoryCalls = 0;
    $sandboxBind->bind(SidecarTransportInterface::class, static function () use ($tenantBindTransport, &$bindFactoryCalls): SidecarTransportInterface {
        $bindFactoryCalls++;

        return $tenantBindTransport;
    });

    expect($manager->connection('default', $sandboxBind))->toBe($tenantBindTransport)
        ->and($manager->connection('default', $sandboxBind))->toBe($tenantBindTransport)
        ->and($bindFactoryCalls)->toBe(1);

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxBind]]);
    expect($tenantBindTransport->disconnectCount)->toBe(1);

    // 3. Lazy singleton() override on SidecarTransport::class under circuit_breaker.enabled = true:
    //    BOTH SidecarManager::connection('default', $sandbox) AND $sandbox->make(CircuitBreakerTransport::class)
    //    MUST wrap the tenant's lazy SidecarTransport in a sandbox-scoped CircuitBreakerTransport (never root!).
    $sandboxInner = clone $root;
    $tenantInner = new SidecarTransport('tcp://127.0.0.1:19876');
    $sandboxInner->singleton(SidecarTransport::class, static fn (): SidecarTransport => $tenantInner);

    $wrappedViaManager = $manager->connection('default', $sandboxInner);
    expect($wrappedViaManager)->toBeInstanceOf(CircuitBreakerTransport::class)
        ->and($wrappedViaManager)->not->toBe($rootDefault);
    $innerProp = (new ReflectionClass(CircuitBreakerTransport::class))->getProperty('inner');
    expect($innerProp->getValue($wrappedViaManager))->toBe($tenantInner);

    $sandboxInnerDirect = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxInnerDirect]]);
    $tenantInnerDirect = new SidecarTransport('tcp://127.0.0.1:19877');
    $sandboxInnerDirect->singleton(SidecarTransport::class, static fn (): SidecarTransport => $tenantInnerDirect);

    $wrappedDirect = $sandboxInnerDirect->make(CircuitBreakerTransport::class);
    expect($wrappedDirect)->toBeInstanceOf(CircuitBreakerTransport::class)
        ->and($wrappedDirect)->not->toBe($rootDefault)
        ->and($innerProp->getValue($wrappedDirect))->toBe($tenantInnerDirect);

    // 4. Lazy singleton() override on CircuitBreakerTransport::class itself.
    $sandboxBreaker = clone $root;
    $tenantBreaker = new CircuitBreakerTransport(new RecordingTransport(), failureThreshold: 2, cooldownSeconds: 1.0);
    $sandboxBreaker->singleton(CircuitBreakerTransport::class, static fn (): CircuitBreakerTransport => $tenantBreaker);
    expect($manager->connection('default', $sandboxBreaker))->toBe($tenantBreaker)
        ->and($manager->connection('default', $sandboxBreaker))->not->toBe($rootDefault);

    // 5. Unmodified single-tenant sandbox with matching config STILL delegates to root persistent transport.
    $sandboxMatching = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxMatching]]);
    expect($manager->connection('default', $sandboxMatching))->toBe($rootDefault);

    // Cleanup sandboxes
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxInterface]]);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxInner]]);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxInnerDirect]]);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxBreaker]]);
});

// ---------------------------------------------------------------------------
// #6 [MEDIUM Overflow + AnTT]: Hard response/batch ceilings prevent PHP_INT_MAX int->float TypeError
// ---------------------------------------------------------------------------

it('Wave48 #6: enforces hard ceilings on SidecarTransport, SidecarEndpointConfig, and PipelinedExchange without PHP_INT_MAX overflow', function (): void {
    expect(SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES)->toBe(256 * 1024 * 1024)
        ->and(SidecarTransport::MAX_ALLOWED_BATCH_CALLS)->toBe(10_000)
        ->and(SidecarTransport::MAX_ALLOWED_BATCH_RESPONSE_BYTES)->toBe(512 * 1024 * 1024)
        ->and(PipelinedExchange::MAX_ALLOWED_RESPONSE_BYTES)->toBe(256 * 1024 * 1024)
        ->and(PipelinedExchange::MAX_ALLOWED_BATCH_RESPONSE_BYTES)->toBe(512 * 1024 * 1024);

    // AnTT-verified clamping helpers cap PHP_INT_MAX cleanly so `$limit + 1` stays a 64-bit int.
    $clampedTransport = SidecarTransport::effectiveMaxResponseBytes(PHP_INT_MAX);
    $clampedPipeline = PipelinedExchange::effectiveLineLimit(PHP_INT_MAX);
    expect($clampedTransport)->toBe(SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES)
        ->and(is_int($clampedTransport + 1))->toBeTrue()
        ->and($clampedPipeline)->toBe(PipelinedExchange::MAX_ALLOWED_RESPONSE_BYTES)
        ->and(is_int($clampedPipeline + 1))->toBeTrue()
        ->and(SidecarTransport::effectiveMaxResponseBytes(0))->toBe(1)
        ->and(PipelinedExchange::effectiveLineLimit(0))->toBe(1);

    // SidecarTransport rejects PHP_INT_MAX and MAX_ALLOWED_* + 1.
    expect(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxResponseBytes: PHP_INT_MAX))
        ->toThrow(InvalidArgumentException::class, 'maxResponseBytes')
        ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxResponseBytes: SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES + 1))
        ->toThrow(InvalidArgumentException::class, 'maxResponseBytes')
        ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxBatchCalls: SidecarTransport::MAX_ALLOWED_BATCH_CALLS + 1))
        ->toThrow(InvalidArgumentException::class, 'maxBatchCalls')
        ->and(fn () => new SidecarTransport('tcp://127.0.0.1:7878', maxBatchResponseBytes: SidecarTransport::MAX_ALLOWED_BATCH_RESPONSE_BYTES + 1))
        ->toThrow(InvalidArgumentException::class, 'maxBatchResponseBytes');

    // SidecarEndpointConfig enforces identical ceilings.
    expect(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', maxResponseBytes: PHP_INT_MAX))
        ->toThrow(InvalidArgumentException::class, 'maxResponseBytes')
        ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', maxBatchCalls: SidecarTransport::MAX_ALLOWED_BATCH_CALLS + 1))
        ->toThrow(InvalidArgumentException::class, 'maxBatchCalls')
        ->and(fn () => new SidecarEndpointConfig('tcp://127.0.0.1:7878', maxBatchResponseBytes: SidecarTransport::MAX_ALLOWED_BATCH_RESPONSE_BYTES + 1))
        ->toThrow(InvalidArgumentException::class, 'maxBatchResponseBytes');

    // Exact ceiling values succeed.
    $atCeiling = new SidecarEndpointConfig(
        endpoint: 'tcp://127.0.0.1:7878',
        maxResponseBytes: SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES,
        maxBatchCalls: SidecarTransport::MAX_ALLOWED_BATCH_CALLS,
        maxBatchResponseBytes: SidecarTransport::MAX_ALLOWED_BATCH_RESPONSE_BYTES,
    );
    expect($atCeiling->maxResponseBytes)->toBe(SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES);

    // PipelinedExchange::run() rejects oversized maxLineBytes and maxBatchResponseBytes before I/O.
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    try {
        expect(fn () => PipelinedExchange::run($pair[0], ["{}\n"], PHP_INT_MAX, 1.0))
            ->toThrow(InvalidArgumentException::class, 'maxLineBytes')
            ->and(fn () => PipelinedExchange::run($pair[0], ["{}\n"], 1024, 1.0, PipelinedExchange::MAX_ALLOWED_BATCH_RESPONSE_BYTES + 1))
            ->toThrow(InvalidArgumentException::class, 'maxBatchResponseBytes');
    } finally {
        fclose($pair[0]);
        fclose($pair[1]);
    }
});

// ---------------------------------------------------------------------------
// #7 [MEDIUM Security]: Redact non-null body in PHP __debugInfo() & SensitiveParameter on HttpBatchResponse
// ---------------------------------------------------------------------------

it('Wave48 #7: redacts non-null body in HttpBatchRequest and HttpBatchResponse __debugInfo() and marks HttpBatchResponse sensitive params', function (): void {
    $reqWithBody = new HttpBatchRequest(
        key: 'req-1',
        url: 'https://api.example.com/v1',
        method: 'POST',
        body: '{"password":"top-secret-req-body"}',
    );
    $reqWithoutBody = HttpBatchRequest::get('req-2', 'https://api.example.com/v1');

    expect($reqWithBody->__debugInfo()['body'])->toBe('[REDACTED]')
        ->and(var_export($reqWithBody->__debugInfo(), true))->not->toContain('top-secret-req-body')
        ->and($reqWithoutBody->__debugInfo()['body'])->toBeNull();

    $respWithBody = new HttpBatchResponse(
        key: 'resp-1',
        ok: true,
        status: 200,
        url: 'https://api.example.com/v1',
        headers: ['Content-Type' => 'application/json'],
        body: '{"refresh_token":"rt_live_secret_999"}',
        errorKind: null,
        errorMessage: 'upstream failed for https://alice:8080 pw@example.com/v1',
        durationMs: 2.5,
    );
    $respWithoutBody = new HttpBatchResponse(
        key: 'resp-2',
        ok: false,
        status: 500,
        url: 'https://api.example.com/v1',
        headers: [],
        body: null,
        errorKind: 'status',
        errorMessage: null,
        durationMs: 1.0,
    );

    $debug = $respWithBody->__debugInfo();
    expect($debug['body'])->toBe('[REDACTED]')
        ->and($debug['errorMessage'])->toBe('upstream failed for https://example.com/v1')
        ->and(var_export($debug, true))->not->toContain('rt_live_secret_999')
        ->and(var_export($debug, true))->not->toContain('alice')
        ->and($respWithoutBody->__debugInfo()['body'])->toBeNull();

    // Reflection check for #[\SensitiveParameter] on HttpBatchResponse::__construct($body, $errorMessage).
    $ref = new ReflectionMethod(HttpBatchResponse::class, '__construct');
    $sensitiveParams = [];
    foreach ($ref->getParameters() as $param) {
        if ($param->getAttributes(SensitiveParameter::class) !== []) {
            $sensitiveParams[] = $param->getName();
        }
    }

    expect($sensitiveParams)->toContain('url', 'headers', 'body', 'errorMessage', 'headerValues');
});
