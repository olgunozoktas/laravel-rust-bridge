<?php

declare(strict_types=1);

use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\Endpoints;

// Memory bounds of a pipelined batch: the reply line limit, and no line after the last expected reply.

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

it('pipeline: keeps no line after the last expected reply, and closes that connection', function (): void {
    $stub = Endpoints::scripted();
    try {
        $transport = new SidecarTransport(endpoint: $stub->readyEndpoint);

        // The stub sends 20 MB of lines that no request asked for after the one reply.
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $replies = $transport->callMany([new SidecarCall('t', 'extra', ['lines' => 400, 'bytes' => 50_000])]);
        $grewBytes = memory_get_peak_usage() - $before;

        expect($replies)->toHaveCount(1)
            ->and($replies[0]->result()['conn'])->toBe(1)
            ->and($grewBytes)->toBeLessThan(2 * 1024 * 1024);

        // An extra line is never read as a reply: the batch closed the socket, or the next call refuses the line and
        // closes it.
        try {
            $conn = $transport->call('t', 'ok')['conn'];
        } catch (SidecarTransportException $exception) {
            expect($exception->getMessage())->toContain('Malformed JSON response');
            $conn = $transport->call('t', 'ok')['conn'];
        }
        expect($conn)->toBe(2);
    } finally {
        $stub->stop();
    }
});

it('pipeline: the exchange keeps one line per frame and marks the extra bytes', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        // Every byte is in the socket before the exchange reads: one reply, then 500 lines that no frame asked for.
        fwrite($server, '{"id":"r1"}'."\n".str_repeat("junk\n", 500));

        $exchange = PipelinedExchange::run($client, ["frame\n"], 1_000, 1.0);

        expect($exchange['lines'])->toBe(['{"id":"r1"}'."\n"])
            ->and($exchange['stop'])->toBeNull()
            ->and($exchange['clean'])->toBeFalse()
            ->and(fread($server, 100))->toBe("frame\n");
    } finally {
        fclose($client);
        fclose($server);
    }
});
