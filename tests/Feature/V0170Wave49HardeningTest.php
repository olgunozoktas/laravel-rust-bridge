<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Sidecar\SidecarManager;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Support\CircuitBreakerTransport;
use Olgun\RustBridge\Support\ContainerInspector;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

// ---------------------------------------------------------------------------
// P1-1: Octane SidecarTransportInterface::class extend() infinite recursion / OOM fix
// ---------------------------------------------------------------------------

it('Wave49 P1-1: ContainerInspector distinguishes binding definitions from extenders without invoking closures', function (): void {
    $root = $this->app;
    $sandbox = clone $root;

    expect(ContainerInspector::hasDistinctBindingDefinition($sandbox, $root, SidecarTransportInterface::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctExtenders($sandbox, $root, SidecarTransportInterface::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctBinding($sandbox, $root, SidecarTransportInterface::class))->toBeFalse();

    $extenderCalls = 0;
    $sandbox->extend(SidecarTransportInterface::class, static function (SidecarTransportInterface $inner) use (&$extenderCalls): SidecarTransportInterface {
        $extenderCalls++;

        return $inner;
    });

    expect(ContainerInspector::hasDistinctBindingDefinition($sandbox, $root, SidecarTransportInterface::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctExtenders($sandbox, $root, SidecarTransportInterface::class))->toBeTrue()
        ->and(ContainerInspector::hasDistinctBinding($sandbox, $root, SidecarTransportInterface::class))->toBeTrue()
        ->and($extenderCalls)->toBe(0);

    $sandboxReplaced = clone $root;
    $sandboxReplaced->bind(SidecarTransportInterface::class, static fn (): SidecarTransportInterface => new RecordingTransport());

    expect(ContainerInspector::hasDistinctBindingDefinition($sandboxReplaced, $root, SidecarTransportInterface::class))->toBeTrue()
        ->and(ContainerInspector::hasDistinctExtenders($sandboxReplaced, $root, SidecarTransportInterface::class))->toBeFalse()
        ->and(ContainerInspector::hasDistinctBinding($sandboxReplaced, $root, SidecarTransportInterface::class))->toBeTrue();
});

it('Wave49 P1-1: Octane sandbox extend(SidecarTransportInterface::class) applies decorator once without infinite recursion or root socket teardown', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', false);

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);
    $rootTransport = $manager->connection('default', $root);

    // 1. Direct `$sandbox->make(SidecarTransportInterface::class)` with extender.
    $sandboxMake = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxMake]]);

    $makeExtenderCalls = 0;
    $makeSeenInner = null;
    $makeDecorator = null;
    $sandboxMake->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner) use (&$makeExtenderCalls, &$makeSeenInner, &$makeDecorator): SidecarTransportInterface {
            $makeExtenderCalls++;
            $makeSeenInner = $inner;

            return $makeDecorator = new class($inner) implements SidecarTransportInterface
            {
                public int $disconnectCount = 0;

                public function __construct(public readonly SidecarTransportInterface $inner) {}

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return $this->inner->call($module, $action, $payload, $idempotent);
                }

                public function disconnect(): void
                {
                    $this->disconnectCount++;
                    $this->inner->disconnect();
                }
            };
        },
    );

    $resolvedViaMake = $sandboxMake->make(SidecarTransportInterface::class);
    expect($resolvedViaMake)->toBe($makeDecorator)
        ->and($makeExtenderCalls)->toBe(1)
        ->and($makeSeenInner)->toBeInstanceOf(SidecarTransport::class)
        ->and($makeSeenInner)->not->toBe($rootTransport, 'extender must receive a fresh sandbox-isolated base transport, never root singleton');

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxMake]]);
    expect($makeDecorator->disconnectCount)->toBe(1);

    // 2. `$manager->connection('default', $sandbox)` with chained extenders applies each extender once and caches per sandbox.
    $sandboxConn = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxConn]]);

    $order = [];
    $connDecorator = null;
    $sandboxConn->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner) use (&$order): SidecarTransportInterface {
            $order[] = 'first';

            return $inner;
        },
    );
    $sandboxConn->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner) use (&$order, &$connDecorator): SidecarTransportInterface {
            $order[] = 'second';

            return $connDecorator = new class($inner) implements SidecarTransportInterface
            {
                public int $disconnectCount = 0;

                public function __construct(public readonly SidecarTransportInterface $inner) {}

                public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
                {
                    return ['decorated' => true];
                }

                public function disconnect(): void
                {
                    $this->disconnectCount++;
                    $this->inner->disconnect();
                }
            };
        },
    );

    $first = $manager->connection('default', $sandboxConn);
    $second = $manager->connection('default', $sandboxConn);
    expect($first)->toBe($connDecorator)
        ->and($second)->toBe($connDecorator)
        ->and($order)->toBe(['first', 'second'])
        ->and($connDecorator->inner)->not->toBe($rootTransport);

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxConn]]);
    expect($connDecorator->disconnectCount)->toBe(1);

    // 3. Re-entry guard: a custom sandbox bind() closure that calls `$manager->connection('default', $sandbox)`
    //    never infinitely recurses and still receives a fresh sandbox-isolated base transport.
    $sandboxReentrant = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxReentrant]]);
    $reentrantBase = null;
    $sandboxReentrant->bind(
        SidecarTransportInterface::class,
        static function (Application $app) use ($manager, &$reentrantBase): SidecarTransportInterface {
            $reentrantBase = $manager->connection('default', $app);

            return $reentrantBase;
        },
    );

    $reentrantResolved = $manager->connection('default', $sandboxReentrant);
    expect($reentrantResolved)->toBe($reentrantBase)
        ->and($reentrantResolved)->toBeInstanceOf(SidecarTransport::class)
        ->and($reentrantResolved)->not->toBe($rootTransport);

    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxReentrant]]);

    // 4. SidecarPipelineInterface resolution on an extended sandbox succeeds without recursion.
    $sandboxPipeline = clone $root;
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandboxPipeline]]);
    $pipelineExtenderCalls = 0;
    $sandboxPipeline->extend(
        SidecarTransportInterface::class,
        static function (SidecarTransportInterface $inner) use (&$pipelineExtenderCalls): SidecarTransportInterface {
            $pipelineExtenderCalls++;

            return $inner;
        },
    );
    $pipeline = $sandboxPipeline->make(SidecarPipelineInterface::class);
    expect($pipeline)->toBeInstanceOf(SidecarPipelineInterface::class)
        ->and($pipeline)->not->toBe($rootTransport)
        ->and($pipelineExtenderCalls)->toBe(1);
    $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxPipeline]]);
});

// ---------------------------------------------------------------------------
// P1-2: Octane CircuitBreakerTransport::class extend() root singleton leak & socket teardown fix
// ---------------------------------------------------------------------------

it('Wave49 P1-2: Octane sandbox extend(CircuitBreakerTransport::class) isolates both breaker and inner socket from root', function (): void {
    /** @var Application $root */
    $root = $this->app;
    $root['config']->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:7878');
    $root['config']->set('rust_bridge.sidecar.circuit_breaker.enabled', true);

    /** @var SidecarManager $manager */
    $manager = $root->make(SidecarManager::class);
    /** @var CircuitBreakerTransport $rootBreaker */
    $rootBreaker = $root->make(CircuitBreakerTransport::class);
    /** @var SidecarTransport $rootInner */
    $rootInner = $root->make(SidecarTransport::class);

    // Attach a live stream pair as root's persistent socket so any accidental disconnect() closes it.
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    $socketProp = (new ReflectionClass(SidecarTransport::class))->getProperty('stream');
    $socketProp->setValue($rootInner, $pair[0]);

    try {
        // Case A: `$sandbox->extend(CircuitBreakerTransport::class, ...)` resolved via `$sandbox->make()`.
        $sandbox = clone $root;
        $root->make('events')->dispatch('Laravel\Octane\Events\RequestReceived', [(object) ['sandbox' => $sandbox]]);

        $extenderCalls = 0;
        $seenBreaker = null;
        $sandbox->extend(
            CircuitBreakerTransport::class,
            static function (CircuitBreakerTransport $breaker) use (&$extenderCalls, &$seenBreaker): CircuitBreakerTransport {
                $extenderCalls++;
                $seenBreaker = $breaker;

                return $breaker;
            },
        );

        $sandboxBreaker = $sandbox->make(CircuitBreakerTransport::class);
        $innerProp = (new ReflectionClass(CircuitBreakerTransport::class))->getProperty('inner');
        $sandboxInner = $innerProp->getValue($sandboxBreaker);

        expect($extenderCalls)->toBe(1)
            ->and($sandboxBreaker)->toBe($seenBreaker)
            ->and($sandboxBreaker)->not->toBe($rootBreaker, 'sandbox breaker must never be root singleton')
            ->and($sandboxInner)->toBeInstanceOf(SidecarTransport::class)
            ->and($sandboxInner)->not->toBe($rootInner, 'sandbox breaker inner must never wrap root live socket');

        // Give sandbox inner its own socket and verify RequestTerminated closes ONLY sandbox socket, NEVER root's!
        $sandboxPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        expect($sandboxPair)->not->toBeFalse();
        $socketProp->setValue($sandboxInner, $sandboxPair[0]);

        $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandbox]]);

        expect($socketProp->getValue($sandboxInner))->toBeNull('sandbox socket must be disconnected on RequestTerminated')
            ->and($socketProp->getValue($rootInner))->toBe($pair[0], 'root persistent socket MUST remain live and untouched');
        fclose($sandboxPair[1]);

        // Case B: `$sandbox->extend(CircuitBreakerTransport::class, ...)` resolved via `$manager->connection('default', $sandbox)`
        //         AND even if RequestReceived wasn't fired (cloned root SidecarTransport still in sandbox->instances).
        $sandboxViaManager = clone $root;
        $sandboxViaManager->forgetInstance(CircuitBreakerTransport::class);
        $mgrExtenderCalls = 0;
        $sandboxViaManager->extend(
            CircuitBreakerTransport::class,
            static function (CircuitBreakerTransport $breaker) use (&$mgrExtenderCalls): CircuitBreakerTransport {
                $mgrExtenderCalls++;

                return $breaker;
            },
        );

        $resolvedViaManager = $manager->connection('default', $sandboxViaManager);
        expect($resolvedViaManager)->toBeInstanceOf(CircuitBreakerTransport::class)
            ->and($mgrExtenderCalls)->toBe(1)
            ->and($resolvedViaManager)->not->toBe($rootBreaker)
            ->and($innerProp->getValue($resolvedViaManager))->not->toBe($rootInner);

        $root->make('events')->dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => $sandboxViaManager]]);
        expect($socketProp->getValue($rootInner))->toBe($pair[0], 'root persistent socket MUST stay live after manager-resolved sandbox teardown');
    } finally {
        $rootInner->disconnect();
        if (is_resource($pair[0])) {
            fclose($pair[0]);
        }
        if (is_resource($pair[1])) {
            fclose($pair[1]);
        }
    }
});

// ---------------------------------------------------------------------------
// P1-3 & P2-6: PHP HttpBatchRequest::redactUrlCredentials() lockstep with Rust policy.rs
// ---------------------------------------------------------------------------

it('Wave49 P1-3: redacts tab-after-CRLF and schemeless :// credential bypasses while keeping chained URLs intact', function (): void {
    $bypasses = [
        // P1-3(a): tab inside CRLF authority continuation (WHATWG URL strips \r, \n, and \t)
        "https://alice:secret\r\n\t@example.com/v1" => 'https://example.com/v1',
        "https://alice:secret\r\n\tpw@example.com/v1" => 'https://example.com/v1',
        "https://alice:secret\n\t\tpw@example.com/v1" => 'https://example.com/v1',
        "https://alice:secret\r\n\tp\tw@example.com/v1" => 'https://example.com/v1',
        "https://alice:secret \r\n\t@example.com/v1" => 'https://example.com/v1',
        // P1-3(b): schemeless `://` preceded by space, tab, digits, punctuation, or CRLF
        'https://alice:secret ://foo@example.com/v1' => 'https://example.com/v1',
        "https://alice:secret\t://foo@example.com/v1" => 'https://example.com/v1',
        'https://alice:secret 123://foo@example.com/v1' => 'https://example.com/v1',
        'https://alice:secret/://foo@example.com/v1' => 'https://example.com/v1',
        "https://alice:secret\r\n://foo@example.com/v1" => 'https://example.com/v1',
        'https://alice:p@ss ://foo@example.com/v1' => 'https://example.com/v1',
        'failed on https://alice:secret ://foo@example.com/v1 (contact ops@example.com)' => 'failed on https://example.com/v1 (contact ops@example.com)',
    ];

    foreach ($bypasses as $raw => $expected) {
        $redacted = HttpBatchRequest::redactUrlCredentials($raw);
        expect($redacted)->toBe($expected)
            ->and($redacted)->not->toContain('alice')
            ->and($redacted)->not->toContain('secret');
    }

    // Valid chained URL with RFC 3986 scheme remains independent boundary.
    $chained = 'failed on https://api.example.com/v1 and https://bob:pw@other.example.com/v2';
    expect(HttpBatchRequest::redactUrlCredentials($chained))
        ->toBe('failed on https://api.example.com/v1 and https://other.example.com/v2');

    // Tab-indented prose line after CRLF still stops at space boundary.
    $tabProse = "failed on https://api.service.internal\r\n\tcontact ops@example.com";
    expect(HttpBatchRequest::redactUrlCredentials($tabProse))->toBe($tabProse);
});

it('Wave49 P2-6: preserves same-line prose emails after valid credential-free host-only URLs without regressing userinfo redaction', function (): void {
    $cleanMessages = [
        'error connecting to https://api.service.internal (contact ops@example.com for help)',
        'error connecting to https://api.service.internal:8443 (contact ops@example.com for help)',
        'error connecting to https://api.service.internal contact ops@example.com',
        'error connecting to https://api.service.internal, ops@example.com',
        'see (https://api.service.internal) ops@example.com',
    ];

    foreach ($cleanMessages as $clean) {
        expect(HttpBatchRequest::redactUrlCredentials($clean))->toBe($clean);
    }

    // Malformed userinfo with colon or single-token tail continues to be stripped.
    expect(HttpBatchRequest::redactUrlCredentials('https://alice:8080 pw@example.com/v1'))->toBe('https://example.com/v1')
        ->and(HttpBatchRequest::redactUrlCredentials('https://alice:8080 pw1 pw2@example.com/v1'))->toBe('https://example.com/v1')
        ->and(HttpBatchRequest::redactUrlCredentials('https://secret_tok en@example.com/v1'))->toBe('https://example.com/v1');
});
