<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

it('executes concurrent HTTP requests end-to-end through the first-party laravel-rust sidecar', function (): void {
    $root = dirname(__DIR__, 2);
    $sidecarBinary = $root.'/target/release/laravel-rust-http-sidecar';

    if (! is_file($sidecarBinary)) {
        $this->markTestSkipped('Build the sidecar first with `cargo build --release -p laravel-rust-http-sidecar`.');
    }

    $httpServer = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        $root.'/tests/Support/local_http_server.php',
    ]);
    $sidecar = ProcessHelper::startAndWaitReady([
        $sidecarBinary,
        '--listen',
        'tcp://127.0.0.1:0',
    ]);

    try {
        config()->set('rust_bridge.sidecar.endpoint', $sidecar->readyEndpoint);
        $this->app->forgetInstance(SidecarTransport::class);
        $this->app->forgetInstance(ConcurrentHttpClient::class);

        /** @var ConcurrentHttpClient $client */
        $client = $this->app->make(ConcurrentHttpClient::class);

        $health = $client->health();
        expect($health['status'])->toBe('ok')
            ->and($health['protocol_version'])->toBe(1)
            ->and($health['modules'])->toContain('laravel-http');

        $baseUrl = $httpServer->readyEndpoint;
        $requests = [];
        for ($i = 1; $i <= 5; $i++) {
            $requests[] = HttpBatchRequest::get(
                key: "slow-{$i}",
                url: "{$baseUrl}/delay/90/item-{$i}",
                headers: ['x-client-header' => "batch-{$i}"],
                timeoutMs: 3000,
            );
        }
        $requests[] = HttpBatchRequest::postJson(
            key: 'echo-post',
            url: "{$baseUrl}/echo",
            payload: ['framework' => 'laravel-13', 'crate' => 'laravel-rust'],
            timeoutMs: 3000,
        );
        $requests[] = HttpBatchRequest::get(
            key: 'missing',
            url: "{$baseUrl}/status/404",
            timeoutMs: 3000,
        );
        $requests[] = HttpBatchRequest::get(
            key: 'timed-out',
            url: "{$baseUrl}/delay/400/slow",
            timeoutMs: 70,
        );

        $result = $client->sendBatch($requests, maxConcurrency: 8);

        // Five 90ms delayed requests must complete concurrently well under sequential 450ms.
        expect($result->crateVersion)->toBe('0.1.4')
            ->and($result->totalDurationMs)->toBeLessThan(380.0)
            ->and(count($result->responses))->toBe(8);

        for ($i = 1; $i <= 5; $i++) {
            $item = $result->get("slow-{$i}");
            expect($item)->not->toBeNull()
                ->and($item->successful())->toBeTrue()
                ->and($item->status)->toBe(200)
                ->and($item->headers['x-item-id'] ?? null)->toBe("item-{$i}");

            $decoded = $item->json();
            expect($decoded['id'])->toBe("item-{$i}")
                ->and($decoded['x_client_header'])->toBe("batch-{$i}");
        }

        $echo = $result->get('echo-post');
        expect($echo)->not->toBeNull()
            ->and($echo->status)->toBe(201)
            ->and($echo->json()['method'])->toBe('POST')
            ->and($echo->json()['body'])->toContain('laravel-rust');

        $missing = $result->get('missing');
        expect($missing)->not->toBeNull()
            ->and($missing->ok)->toBeTrue()
            ->and($missing->status)->toBe(404)
            ->and($missing->successful())->toBeFalse();

        $timedOut = $result->get('timed-out');
        expect($timedOut)->not->toBeNull()
            ->and($timedOut->ok)->toBeFalse()
            ->and($timedOut->errorKind)->toBe('timeout');
    } finally {
        $sidecar->stop();
        $httpServer->stop();
    }
});

it('raises SidecarTransportException when sidecar endpoint is unreachable', function (): void {
    config()->set('rust_bridge.sidecar.endpoint', 'tcp://127.0.0.1:1');
    config()->set('rust_bridge.sidecar.connect_timeout_seconds', 0.2);
    $this->app->forgetInstance(SidecarTransport::class);
    $this->app->forgetInstance(ConcurrentHttpClient::class);

    /** @var ConcurrentHttpClient $client */
    $client = $this->app->make(ConcurrentHttpClient::class);

    expect(fn () => $client->health())
        ->toThrow(SidecarTransportException::class, 'Could not connect to the Rust sidecar');
});
