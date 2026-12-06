<?php

declare(strict_types=1);

/**
 * Sidecar pipelining benchmark: N single `call()`s against one `callMany()` batch of N calls.
 *
 * Starts the async-fanout reference sidecar on `tcp://127.0.0.1:0` and on a `unix://` socket inside `target/`, then
 * sends `system.health` frames on one persistent connection per transport. Each round runs the N calls one by one and
 * then as one pipelined batch. It prints the median time per call of each mode over the rounds.
 *
 * Usage:
 *   cargo build --release -p laravel-rust-async-fanout-sidecar
 *   php benchmarks/run_sidecar_pipeline_bench.php [--batch=1000] [--rounds=20] [--json-out=path.json]
 */

use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
require $root.'/tests/Support/ProcessHelper.php';

$options = getopt('', ['batch::', 'rounds::', 'json-out::']);
$batch = max(1, (int) ($options['batch'] ?? 1_000));
$rounds = max(1, (int) ($options['rounds'] ?? 20));
$jsonOut = isset($options['json-out']) ? (string) $options['json-out'] : null;

$sidecarBin = $root.'/target/release/laravel-rust-async-fanout-sidecar';
if (! is_file($sidecarBin)) {
    fwrite(STDERR, "Build the sidecar first: cargo build --release -p laravel-rust-async-fanout-sidecar\n");
    exit(1);
}

// A short relative socket path: a Unix socket path must stay under 104 bytes on macOS.
chdir($root);
$socketPath = sprintf('target/pipeline-%d.sock', getmypid());

/**
 * @return array{single_us_per_call: float, pipelined_us_per_call: float, speedup: float}
 */
$measure = static function (string $listen) use ($sidecarBin, $batch, $rounds): array {
    $sidecar = ProcessHelper::startAndWaitReady([$sidecarBin, '--listen', $listen]);

    try {
        $transport = new SidecarTransport($sidecar->readyEndpoint);
        $calls = array_fill(0, $batch, new SidecarCall('system', 'health'));

        // Warm up the connection and both code paths.
        $transport->callMany($calls);
        for ($i = 0; $i < $batch; $i++) {
            $transport->call('system', 'health', [], idempotent: true);
        }

        $single = [];
        $pipelined = [];
        for ($round = 0; $round < $rounds; $round++) {
            $started = hrtime(true);
            for ($i = 0; $i < $batch; $i++) {
                $transport->call('system', 'health', [], idempotent: true);
            }
            $single[] = (hrtime(true) - $started) / 1_000 / $batch;

            $started = hrtime(true);
            $replies = $transport->callMany($calls, idempotent: true);
            $pipelined[] = (hrtime(true) - $started) / 1_000 / $batch;

            foreach ($replies as $reply) {
                $reply->result();
            }
        }

        $transport->disconnect();
    } finally {
        $sidecar->stop();
    }

    $median = static function (array $samples): float {
        sort($samples);

        return $samples[intdiv(count($samples), 2)];
    };

    $singleMedian = $median($single);
    $pipelinedMedian = $median($pipelined);

    return [
        'single_us_per_call' => round($singleMedian, 3),
        'pipelined_us_per_call' => round($pipelinedMedian, 3),
        'speedup' => round($singleMedian / max(0.001, $pipelinedMedian), 2),
    ];
};

$results = [
    'measured_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'php_version' => PHP_VERSION,
    'batch' => $batch,
    'rounds' => $rounds,
    'tcp' => $measure('tcp://127.0.0.1:0'),
    'unix' => PHP_OS_FAMILY === 'Windows' ? null : $measure('unix://'.$socketPath),
];

printf("Sidecar pipelining, %d x system.health per round, median of %d rounds\n", $batch, $rounds);
foreach (['tcp', 'unix'] as $transport) {
    if ($results[$transport] === null) {
        continue;
    }
    $row = $results[$transport];
    printf(
        "  %-4s single call() %8.3f us/call | callMany() %8.3f us/call | %.2fx\n",
        $transport,
        $row['single_us_per_call'],
        $row['pipelined_us_per_call'],
        $row['speedup'],
    );
}

if ($jsonOut !== null) {
    file_put_contents($jsonOut, json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
}
