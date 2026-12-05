<?php

declare(strict_types=1);

/**
 * Sidecar round-trip benchmark: TCP loopback vs Unix domain socket.
 *
 * Starts the async-fanout reference sidecar twice (once on `tcp://127.0.0.1:0`, once on a `unix://` socket inside
 * `target/`), then sends `system.health` frames through `SidecarTransport` on one persistent connection per
 * transport. It prints the mean, median and p95 round trip in microseconds, and the sidecar CPU time per call.
 *
 * Usage:
 *   cargo build --release -p laravel-rust-async-fanout-sidecar
 *   php benchmarks/run_sidecar_rtt_bench.php [--iterations=100000] [--warmup=2000] [--json-out=path.json]
 *
 * Set TOKIO_WORKER_THREADS=<n> before the command to measure the sidecar with fewer Tokio worker threads.
 */

use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
require $root.'/tests/Support/ProcessHelper.php';

$options = getopt('', ['iterations::', 'warmup::', 'json-out::']);
$iterations = max(1, (int) ($options['iterations'] ?? 100_000));
$warmup = max(0, (int) ($options['warmup'] ?? 2_000));
$jsonOut = isset($options['json-out']) ? (string) $options['json-out'] : null;

$sidecarBin = $root.'/target/release/laravel-rust-async-fanout-sidecar';
if (! is_file($sidecarBin)) {
    fwrite(STDERR, "Build the sidecar first: cargo build --release -p laravel-rust-async-fanout-sidecar\n");
    exit(1);
}

// A short relative socket path: a Unix socket path must stay under 104 bytes on macOS.
chdir($root);
$socketPath = sprintf('target/rtt-%d.sock', getmypid());

/**
 * @return array{mean_us: float, median_us: float, p95_us: float, sidecar_cpu_us_per_call: float|null}
 */
$measure = static function (string $listen) use ($sidecarBin, $iterations, $warmup): array {
    $sidecar = ProcessHelper::startAndWaitReady([$sidecarBin, '--listen', $listen]);

    try {
        $transport = new SidecarTransport($sidecar->readyEndpoint);
        for ($i = 0; $i < $warmup; $i++) {
            $transport->call('system', 'health', [], idempotent: true);
        }

        $pid = $sidecar->pid();
        $cpuBefore = $pid !== null ? processCpuSeconds($pid) : null;

        $samples = [];
        for ($i = 0; $i < $iterations; $i++) {
            $started = hrtime(true);
            $transport->call('system', 'health', [], idempotent: true);
            $samples[] = (hrtime(true) - $started) / 1_000;
        }

        $cpuAfter = $pid !== null ? processCpuSeconds($pid) : null;
        $transport->disconnect();
    } finally {
        $sidecar->stop();
    }

    sort($samples);
    $count = count($samples);

    return [
        'mean_us' => round(array_sum($samples) / $count, 3),
        'median_us' => round($samples[intdiv($count, 2)], 3),
        'p95_us' => round($samples[min($count - 1, (int) floor($count * 0.95))], 3),
        'sidecar_cpu_us_per_call' => $cpuBefore !== null && $cpuAfter !== null
            ? round(($cpuAfter - $cpuBefore) * 1_000_000 / $iterations, 3)
            : null,
    ];
};

/** Reads the CPU time (user + system) of a process from `ps`, in seconds. */
function processCpuSeconds(int $pid): ?float
{
    $raw = trim((string) shell_exec(sprintf('ps -o time= -p %d', $pid)));
    if (preg_match('/^(?:(\d+)-)?(?:(\d+):)?(\d+):(\d+(?:\.\d+)?)$/', $raw, $m) !== 1) {
        return null;
    }

    return ((int) $m[1]) * 86_400 + ((int) $m[2]) * 3_600 + ((int) $m[3]) * 60 + (float) $m[4];
}

$results = [
    'measured_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'php_version' => PHP_VERSION,
    'iterations' => $iterations,
    'tokio_worker_threads' => getenv('TOKIO_WORKER_THREADS') ?: 'default (one per CPU core)',
    'tcp' => $measure('tcp://127.0.0.1:0'),
    'unix' => PHP_OS_FAMILY === 'Windows' ? null : $measure('unix://'.$socketPath),
];

printf("Sidecar round trip, %d x system.health on one persistent connection\n", $iterations);
foreach (['tcp', 'unix'] as $transport) {
    if ($results[$transport] === null) {
        continue;
    }
    $row = $results[$transport];
    printf(
        "  %-4s mean %8.3f us | median %8.3f us | p95 %8.3f us | sidecar CPU %s us/call\n",
        $transport,
        $row['mean_us'],
        $row['median_us'],
        $row['p95_us'],
        $row['sidecar_cpu_us_per_call'] === null ? 'n/a' : sprintf('%.3f', $row['sidecar_cpu_us_per_call']),
    );
}

if ($jsonOut !== null) {
    file_put_contents($jsonOut, json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
}
