<?php

declare(strict_types=1);

use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarReply;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

/**
 * @param  list<SidecarReply>  $replies
 * @return list<string>
 */
function pipelineOutcomes(array $replies): array
{
    return array_map(
        static fn (SidecarReply $reply): string => $reply->isOk() ? 'ok' : (string) $reply->error()?->getMessage(),
        $replies,
    );
}

it('pipeline: answers every call of a batch in order on one connection', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);
        $calls = array_map(static fn (int $n): SidecarCall => new SidecarCall('t', 'echo', ['n' => $n]), range(0, 199));

        $replies = $transport->callMany($calls);

        expect($replies)->toHaveCount(200);
        foreach ($replies as $n => $reply) {
            $result = $reply->result();
            $request = json_decode($result['raw'], true, 512, JSON_THROW_ON_ERROR);
            expect($result['conn'])->toBe(1)
                ->and($request['payload']['n'])->toBe($n)
                ->and($request['id'])->toBe('r'.($n + 1));
        }

        // The connection stays open and in step: the next single call uses it.
        expect($transport->call('t', 'ok')['conn'])->toBe(1);
    } finally {
        $stub->stop();
    }
});

it('pipeline: works against the real Rust sidecar', function (): void {
    $binary = dirname(__DIR__, 2).'/target/release/laravel-rust-async-fanout-sidecar';
    if (! is_file($binary)) {
        $this->markTestSkipped('Build laravel-rust-async-fanout-sidecar first.');
    }

    $sidecar = ProcessHelper::startAndWaitReady([$binary, '--listen', 'tcp://127.0.0.1:0']);
    try {
        $transport = new SidecarTransport(endpoint: $sidecar->readyEndpoint);
        $calls = array_fill(0, 1000, new SidecarCall('system', 'health'));
        $calls[500] = new SidecarCall('missing', 'action');

        $replies = $transport->callMany($calls);

        expect($replies)->toHaveCount(1000)
            ->and($replies[0]->result()['protocol_version'])->toBe(1)
            ->and($replies[999]->result()['status'])->toBe('ok')
            ->and($replies[500]->isOk())->toBeFalse()
            ->and($replies[500]->error()?->context()['error_code'] ?? null)->toBe('UNKNOWN_MODULE')
            ->and(count(array_filter($replies, static fn (SidecarReply $reply): bool => $reply->isOk())))->toBe(999);
    } finally {
        $sidecar->stop();
    }
});

it('pipeline: an RPC error fails only its own call', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $replies = $transport->callMany([
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'rpc_error', ['code' => 'INVALID_INPUT', 'message' => 'bad n']),
            new SidecarCall('t', 'ok'),
        ]);

        expect(pipelineOutcomes($replies))->toBe(['ok', 'Rust sidecar rejected t.rpc_error [INVALID_INPUT]: bad n', 'ok'])
            ->and($replies[1]->error()?->isTransportFailure())->toBeFalse()
            ->and(fn () => $replies[1]->result())->toThrow(SidecarTransportException::class, 'bad n')
            ->and($transport->call('t', 'ok')['conn'])->toBe(1);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a reply with another id fails its call and every later call, then reconnects', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $replies = $transport->callMany([
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'wrong_id'),
            new SidecarCall('t', 'ok'),
        ]);

        expect($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->error()?->getMessage())->toContain('Mismatched response ID (expected r2, got stale)')
            ->and($replies[2]->error()?->getMessage())->toContain('No reply: an earlier call of this pipelined batch failed')
            ->and($replies[2]->error()?->isTransportFailure())->toBeTrue()
            ->and($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a connection that closes mid-batch fails the first unanswered call and the rest', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $replies = $transport->callMany([
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'close'),
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'ok'),
        ]);

        expect(pipelineOutcomes($replies))->toBe([
            'ok',
            'Invalid protocol response from sidecar "'.$stub->readyEndpoint.'": Sidecar closed the connection before it answered this call.',
            'Invalid protocol response from sidecar "'.$stub->readyEndpoint.'": No reply: an earlier call of this pipelined batch failed on the connection. The sidecar may have run this call.',
            'Invalid protocol response from sidecar "'.$stub->readyEndpoint.'": No reply: an earlier call of this pipelined batch failed on the connection. The sidecar may have run this call.',
        ])->and($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('pipeline: large requests and large replies do not deadlock', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, readTimeoutSeconds: 10.0);
        $calls = array_map(
            static fn (int $n): SidecarCall => new SidecarCall('t', 'huge', ['bytes' => 400_000, 'fill' => str_repeat('p', 300_000), 'n' => $n]),
            range(0, 39),
        );

        $started = hrtime(true);
        $replies = $transport->callMany($calls);
        $seconds = (hrtime(true) - $started) / 1e9;

        expect(pipelineOutcomes($replies))->toBe(array_fill(0, 40, 'ok'))
            ->and(strlen($replies[39]->result()['pad']))->toBe(400_000)
            ->and($seconds)->toBeLessThan(5.0);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a reply over the size limit fails its call and the rest', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, maxResponseBytes: 100_000);

        $replies = $transport->callMany([
            new SidecarCall('t', 'huge', ['bytes' => 50_000]),
            new SidecarCall('t', 'huge', ['bytes' => 300_000]),
            new SidecarCall('t', 'ok'),
        ]);

        expect($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->error()?->getMessage())->toContain('exceeds the 100000 byte limit')
            ->and($replies[2]->error()?->getMessage())->toContain('No reply: an earlier call')
            ->and($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a reply line that never ends fails as soon as it passes the size limit', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, readTimeoutSeconds: 5.0, maxResponseBytes: 100_000);

        $started = hrtime(true);
        $replies = $transport->callMany([new SidecarCall('t', 'huge_open', ['bytes' => 300_000, 'ms' => 3000])]);
        $seconds = (hrtime(true) - $started) / 1e9;

        // Without the limit on the open line, PHP would keep the bytes and wait for the 5 s timeout.
        expect($replies[0]->error()?->getMessage())->toContain('exceeds the 100000 byte limit')
            ->and($seconds)->toBeLessThan(2.0);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a whole reply line over the size limit in one read fails its call', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, maxResponseBytes: 1_000);

        $replies = $transport->callMany([new SidecarCall('t', 'huge', ['bytes' => 5_000]), new SidecarCall('t', 'ok')]);

        expect($replies[0]->error()?->getMessage())->toContain('exceeds the 1000 byte limit')
            ->and($replies[1]->error()?->getMessage())->toContain('No reply: an earlier call');
    } finally {
        $stub->stop();
    }
});

it('pipeline: a silent sidecar times out the waiting call and fails the rest', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, readTimeoutSeconds: 0.3);

        $started = hrtime(true);
        $replies = $transport->callMany([
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'slow', ['ms' => 1500]),
            new SidecarCall('t', 'ok'),
        ]);
        $seconds = (hrtime(true) - $started) / 1e9;

        expect($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->error()?->getMessage())->toContain('Timed out after 0.30s waiting for sidecar response')
            ->and($replies[1]->error()?->getMessage())->toContain('on t.slow')
            ->and($replies[2]->error()?->getMessage())->toContain('No reply: an earlier call')
            ->and($seconds)->toBeLessThan(1.2);
    } finally {
        $stub->stop();
    }
});

it('pipeline: the sidecar rejection of a frame is a request error, and the rest get no reply', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        $replies = $transport->callMany([
            new SidecarCall('t', 'ok'),
            new SidecarCall('t', 'rejected'),
            new SidecarCall('t', 'ok'),
        ]);

        expect($replies[0]->isOk())->toBeTrue()
            ->and($replies[1]->error()?->context()['error_code'] ?? null)->toBe('MALFORMED_JSON')
            ->and($replies[1]->error()?->isTransportFailure())->toBeFalse()
            ->and($replies[2]->error()?->getMessage())->toContain('No reply: an earlier call')
            ->and($transport->call('t', 'ok')['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a write error after the sidecar closes still reads the replies that arrived', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);
        $calls = [new SidecarCall('t', 'rejected')];
        for ($i = 0; $i < 60; $i++) {
            $calls[] = new SidecarCall('t', 'ok', ['fill' => str_repeat('p', 200_000)]);
        }

        // The stub rejects the first frame and closes while PHP still writes 12 MB of later frames.
        $replies = $transport->callMany($calls);

        expect($replies[0]->error()?->context()['error_code'] ?? null)->toBe('MALFORMED_JSON')
            ->and($replies[60]->error()?->getMessage())->toContain('No reply: an earlier call');
    } finally {
        $stub->stop();
    }
});

it('pipeline: refuses a batch before it sends a frame when a payload cannot be encoded', function (): void {
    $stub = ProcessHelper::startAndWaitReady([PHP_BINARY, dirname(__DIR__).'/Support/drop_after_first_sidecar.php']);
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        expect(fn () => $transport->callMany([
            new SidecarCall('orders', 'charge'),
            new SidecarCall('orders', 'charge', ['bad' => "\xB1\x31"]),
        ]))->toThrow(SidecarTransportException::class, 'Failed to encode request JSON');

        // The stub counts each frame it receives: the first charge was never sent.
        $audit = $transport->call('system', 'audit', [], idempotent: true);
        expect($audit['conn'])->toBe(1)
            ->and($audit['counts'])->toBe(['audit' => 1]);
    } finally {
        $stub->stop();
    }
});

it('pipeline: refuses an item that is not a SidecarCall, and an empty call', function (): void {
    $transport = new SidecarTransport(endpoint: Endpoints::closedTcp());

    expect(fn () => $transport->callMany([new SidecarCall('t', 'ok'), ['module' => 't']]))
        ->toThrow(InvalidArgumentException::class, 'callMany() item 1 is not a')
        ->and(fn () => new SidecarCall('', 'ok'))->toThrow(InvalidArgumentException::class, 'needs a module and an action')
        ->and(fn () => new SidecarCall('t', ''))->toThrow(InvalidArgumentException::class, 'needs a module and an action');
});

it('pipeline: an empty batch returns no replies and opens no connection', function (): void {
    $transport = new SidecarTransport(endpoint: Endpoints::closedTcp());

    expect($transport->callMany([]))->toBe([]);
});

it('pipeline: throws when it cannot connect', function (): void {
    $transport = new SidecarTransport(endpoint: Endpoints::closedTcp(), connectTimeoutSeconds: 0.5);

    expect(fn () => $transport->callMany([new SidecarCall('t', 'ok')]))
        ->toThrow(SidecarTransportException::class, 'Could not connect to the Rust sidecar');
});

it('pipeline: a dropped reused connection repeats the batch only when it is idempotent', function (): void {
    $script = dirname(__DIR__).'/Support/drop_after_first_sidecar.php';

    $stub = ProcessHelper::startAndWaitReady([PHP_BINARY, $script]);
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);
        expect($transport->call('system', 'warmup', [], idempotent: true)['conn'])->toBe(1);

        $replies = $transport->callMany([new SidecarCall('orders', 'charge'), new SidecarCall('orders', 'charge')]);
        expect($replies[0]->error()?->getMessage())->toContain('closed the connection before it answered this call')
            ->and($replies[1]->error()?->getMessage())->toContain('No reply: an earlier call');

        // The stub received the first charge once and closed: nothing was sent again.
        expect($transport->call('system', 'audit', [], idempotent: true)['counts']['charge'] ?? 0)->toBe(1);
    } finally {
        $stub->stop();
    }

    $stub = ProcessHelper::startAndWaitReady([PHP_BINARY, $script]);
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);
        expect($transport->call('system', 'warmup', [], idempotent: true)['conn'])->toBe(1);

        $replies = $transport->callMany([new SidecarCall('system', 'health'), new SidecarCall('system', 'health')], idempotent: true);
        expect($replies[0]->result()['conn'])->toBe(2)
            ->and($replies[1]->result()['counts']['health'] ?? 0)->toBe(3);
    } finally {
        $stub->stop();
    }
});

it('pipeline: a non-persistent transport closes the connection after the batch', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint, persistent: false);

        expect($transport->callMany([new SidecarCall('t', 'ok'), new SidecarCall('t', 'ok')])[1]->result()['conn'])->toBe(1)
            ->and($transport->callMany([new SidecarCall('t', 'ok')])[0]->result()['conn'])->toBe(2);
    } finally {
        $stub->stop();
    }
});
