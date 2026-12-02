<?php

declare(strict_types=1);

/**
 * PHP vs Laravel Rust Bridge Concurrency & Async I/O Benchmark.
 *
 * Compares two high-concurrency workloads directly on this machine:
 *
 *   1. Massive Async Fan-Out (inspired by the 100,000 1-second jobs demo):
 *      - PHP sequential baseline (measured 3x 1000ms + exact 100,000x calculation)
 *      - PHP 8.4 Fibers + timer loop (1,000 and 10,000 concurrent 1-second jobs, measuring wall time, CPU, peak PHP memory)
 *      - Laravel PHP -> Rust Tokio sidecar (1,000, 10,000, and 100,000 concurrent 1-second jobs, measuring wall time, CPU, RSS)
 *
 *   2. Real Concurrent HTTP Requests against a local Tokio keep-alive server:
 *      - 50 concurrent 100ms HTTP requests: PHP sequential vs PHP curl_multi (Laravel Http::pool engine) vs laravel-rust 0.1.4 sidecar
 *      - 200 concurrent 100ms HTTP requests: PHP curl_multi vs laravel-rust 0.1.4 sidecar
 *      - 5 consecutive batches x 100 concurrent 50ms HTTP requests (500 calls total):
 *        PHP fresh curl_multi per request (PHP-FPM / Horizon model) vs long-lived laravel-rust sidecar connection pool
 */

use Olgun\RustBridge\Examples\AsyncFanout\TokioConcurrentTaskRunner;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelRustHttpClient;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
require $root.'/tests/Support/ProcessHelper.php';

$options = getopt('', ['json-out::', 'skip-http']);
$jsonOut = isset($options['json-out']) ? (string) $options['json-out'] : null;
$skipHttp = array_key_exists('skip-http', $options);

$fanoutSidecarBin = $root.'/target/release/laravel-rust-async-fanout-sidecar';
$httpSidecarBin = $root.'/target/release/laravel-rust-http-sidecar';
$benchBin = $root.'/target/release/laravel-rust-bridge-bench';

if (! is_file($fanoutSidecarBin) || (! $skipHttp && (! is_file($httpSidecarBin) || ! is_file($benchBin)))) {
    fwrite(STDERR, "Build release binaries first: cargo build --release -p laravel-rust-async-fanout-sidecar -p laravel-rust-http-sidecar -p laravel-rust-bridge-bench\n");
    exit(1);
}

$fanoutSidecar = ProcessHelper::startAndWaitReady([
    $fanoutSidecarBin,
    '--listen',
    'tcp://127.0.0.1:0',
]);
$httpSidecar = $skipHttp ? null : ProcessHelper::startAndWaitReady([
    $httpSidecarBin,
    '--listen',
    'tcp://127.0.0.1:0',
]);
$httpServer = $skipHttp ? null : ProcessHelper::startAndWaitReady([
    $benchBin,
    '--http-server',
    '--listen',
    '127.0.0.1:0',
]);

try {
    $fanoutTransport = new SidecarTransport(
        endpoint: $fanoutSidecar->readyEndpoint,
        connectTimeoutSeconds: 5.0,
        readTimeoutSeconds: 60.0,
        persistent: true,
    );
    $taskRunner = new TokioConcurrentTaskRunner($fanoutTransport);

    $httpClient = null;
    $health = $fanoutTransport->call('system', 'health', [], idempotent: true);
    if ($httpSidecar !== null) {
        $httpTransport = new SidecarTransport(
            endpoint: $httpSidecar->readyEndpoint,
            connectTimeoutSeconds: 5.0,
            readTimeoutSeconds: 60.0,
            persistent: true,
        );
        $httpClient = new LaravelRustHttpClient($httpTransport, defaultMaxConcurrency: 128);
        $health = [
            'async_fanout' => $health,
            'laravel_http' => $httpClient->health(),
        ];
    }

    echo "\n=== Workload 1: Massive Async Fan-Out (1-second simulated I/O jobs) ===\n";

    // 1a. PHP sequential sample (3 x 1000ms) -> exact math for 100,000.
    $seqSampleStart = hrtime(true);
    for ($i = 0; $i < 3; $i++) {
        usleep(1_000_000);
    }
    $seqSampleMs = (hrtime(true) - $seqSampleStart) / 1_000_000.0;
    $seq100kHours = (100_000 * 1.0) / 3600.0;

    // 1b. PHP 8.4 Fibers at 1,000 and 10,000 concurrent 1-second jobs (run in isolated child PHP processes for exact peak memory).
    $phpFibers1k = runPhpFibersChild($root, 1_000, 1000);
    $phpFibers10k = runPhpFibersChild($root, 10_000, 1000);

    // 1c. Laravel PHP -> Rust Tokio Sidecar at 1,000, 10,000, and 100,000 concurrent 1-second jobs.
    $rustFanout = [];
    foreach ([1_000, 10_000, 100_000] as $count) {
        $phpStart = hrtime(true);
        $report = $taskRunner->runSimulatedIoJobs($count, 1000);
        $phpEndToEndMs = (hrtime(true) - $phpStart) / 1_000_000.0;

        $rustFanout[(string) $count] = [
            'completed_jobs' => $report->completedJobs,
            'delay_ms' => $report->delayMs,
            'php_end_to_end_ms' => round($phpEndToEndMs, 3),
            'sidecar_wall_ms' => round($report->wallMs, 3),
            'ipc_overhead_ms' => round(max(0.0, $phpEndToEndMs - $report->wallMs), 3),
            'effective_speedup_x' => round($report->effectiveSpeedupX, 1),
            'jobs_per_second' => round($report->jobsPerSecond, 1),
            'cpu_total_ms' => round($report->cpuTotalMs, 3),
            'rss_before_mb' => round($report->rssBeforeMb, 2),
            'rss_peak_mb' => round($report->rssPeakMb, 2),
            'rss_delta_mb' => round(max(0.0, $report->rssPeakMb - $report->rssBeforeMb), 2),
            'bytes_per_job' => (int) round((max(0.0, $report->rssPeakMb - $report->rssBeforeMb) * 1024 * 1024) / $count),
        ];
    }

    echo sprintf(
        "%-34s %10s %12s %12s %12s %12s\n",
        'Runner',
        'Jobs',
        'Wall (ms)',
        'CPU (ms)',
        'Peak Mem MB',
        'Bytes / Job',
    );
    echo str_repeat('-', 96)."\n";
    echo sprintf(
        "%-34s %10s %12.1f %12s %12s %12s\n",
        'PHP sequential (3-job sample)',
        '3',
        $seqSampleMs,
        '~0.5',
        'n/a',
        'n/a',
    );
    echo sprintf(
        "%-34s %10s %12s %12s %12s %12s\n",
        'PHP sequential (100k exact math)',
        '100,000',
        '100,000,000',
        'n/a',
        '27h 46m 40s',
        'n/a',
    );
    foreach ([$phpFibers1k, $phpFibers10k] as $row) {
        echo sprintf(
            "%-34s %10s %12.1f %12.1f %12.2f %12s\n",
            'PHP 8.4 Fibers (event loop)',
            number_format($row['jobs']),
            $row['wall_ms'],
            $row['cpu_total_ms'],
            $row['peak_php_mem_mb'],
            number_format($row['bytes_per_job']),
        );
    }
    foreach ($rustFanout as $countStr => $row) {
        echo sprintf(
            "%-34s %10s %12.1f %12.1f %12.2f %12s\n",
            'PHP -> Rust Tokio sidecar',
            number_format((int) $countStr),
            $row['php_end_to_end_ms'],
            $row['cpu_total_ms'],
            $row['rss_peak_mb'],
            number_format($row['bytes_per_job']),
        );
    }

    $httpBench = null;
    if ($httpServer !== null && $httpClient !== null) {
        $baseUrl = $httpServer->readyEndpoint;

        echo "\n=== Workload 2: Real Concurrent HTTP Requests (Tokio keep-alive local server) ===\n";

        // 2a. 50 x 100ms requests: PHP sequential vs PHP curl_multi vs laravel-rust 0.1.4 sidecar
        $http50Seq = benchPhpCurlSequential($baseUrl, 50, 100);
        $http50CurlMulti = benchPhpCurlMulti($baseUrl, 50, 100);
        $http50Rust = benchLaravelRustHttp($httpClient, $baseUrl, 50, 100, 128);

        // 2b. 200 x 100ms requests: PHP curl_multi vs laravel-rust 0.1.4 sidecar (matching 1-wave concurrency)
        $http200CurlMulti = benchPhpCurlMulti($baseUrl, 200, 100);
        $http200Rust = benchLaravelRustHttp($httpClient, $baseUrl, 200, 100, 256);

        // 2c. 5 consecutive batches x 100 concurrent 50ms requests (500 total HTTP requests):
        //     Fresh curl_multi per request (PHP-FPM / Horizon model) vs long-lived laravel-rust pooled client.
        $warmCurlMulti = benchRepeatedBatches(
            5,
            static fn (): array => benchPhpCurlMulti($baseUrl, 100, 50),
        );
        $warmRust = benchRepeatedBatches(
            5,
            static fn (): array => benchLaravelRustHttp($httpClient, $baseUrl, 100, 50, 128),
        );

        echo sprintf(
            "%-44s %10s %11s %11s %12s\n",
            'Scenario / Client',
            'Requests',
            'Wall (ms)',
            'PHP CPU ms',
            'Speedup',
        );
        echo str_repeat('-', 92)."\n";
        echo sprintf("%-44s %10d %11.1f %11.2f %12s\n", '50x100ms | PHP sequential (curl_exec)', 50, $http50Seq['wall_ms'], $http50Seq['php_cpu_ms'], '1.00x');
        echo sprintf("%-44s %10d %11.1f %11.2f %11.1fx\n", '50x100ms | PHP curl_multi (Http::pool)', 50, $http50CurlMulti['wall_ms'], $http50CurlMulti['php_cpu_ms'], $http50Seq['wall_ms'] / max(0.1, $http50CurlMulti['wall_ms']));
        echo sprintf("%-44s %10d %11.1f %11.2f %11.1fx\n", '50x100ms | PHP -> laravel-rust 0.1.4', 50, $http50Rust['wall_ms'], $http50Rust['php_cpu_ms'], $http50Seq['wall_ms'] / max(0.1, $http50Rust['wall_ms']));
        echo str_repeat('-', 92)."\n";
        echo sprintf("%-44s %10d %11.1f %11.2f %12s\n", '200x100ms | PHP curl_multi (Http::pool)', 200, $http200CurlMulti['wall_ms'], $http200CurlMulti['php_cpu_ms'], '1.00x');
        echo sprintf("%-44s %10d %11.1f %11.2f %11.2fx\n", '200x100ms | PHP -> laravel-rust 0.1.4', 200, $http200Rust['wall_ms'], $http200Rust['php_cpu_ms'], $http200CurlMulti['wall_ms'] / max(0.1, $http200Rust['wall_ms']));
        echo str_repeat('-', 92)."\n";
        echo sprintf("%-44s %10d %11.1f %11.2f %12s\n", '5x100x50ms | PHP fresh curl_multi / req', 500, $warmCurlMulti['total_wall_ms'], $warmCurlMulti['total_php_cpu_ms'], '1.00x');
        echo sprintf("%-44s %10d %11.1f %11.2f %11.2fx\n", '5x100x50ms | PHP -> laravel-rust pooled', 500, $warmRust['total_wall_ms'], $warmRust['total_php_cpu_ms'], $warmCurlMulti['total_wall_ms'] / max(0.1, $warmRust['total_wall_ms']));

        $httpBench = [
            'batch_50_x_100ms' => [
                'php_sequential' => $http50Seq,
                'php_curl_multi' => $http50CurlMulti,
                'laravel_rust_sidecar' => $http50Rust,
            ],
            'batch_200_x_100ms' => [
                'php_curl_multi' => $http200CurlMulti,
                'laravel_rust_sidecar' => $http200Rust,
            ],
            'warm_5_batches_x_100_x_50ms' => [
                'php_fresh_curl_multi' => $warmCurlMulti,
                'laravel_rust_pooled_sidecar' => $warmRust,
            ],
        ];
    }

    $output = [
        'measured_at' => gmdate('c'),
        'php_version' => PHP_VERSION,
        'os' => PHP_OS_FAMILY.' '.php_uname('m'),
        'sidecar_health' => $health,
        'workload_1_massive_async_fanout' => [
            'php_sequential_3_x_1000ms_ms' => round($seqSampleMs, 3),
            'php_sequential_100k_hours' => round($seq100kHours, 2),
            'php_fibers_1k' => $phpFibers1k,
            'php_fibers_10k' => $phpFibers10k,
            'rust_tokio_sidecar' => $rustFanout,
        ],
        'workload_2_concurrent_http' => $httpBench,
    ];

    if ($jsonOut !== null && $jsonOut !== '') {
        file_put_contents($jsonOut, json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    }

    echo "\n";
} finally {
    $fanoutSidecar->stop();
    if ($httpSidecar !== null) {
        $httpSidecar->stop();
    }
    if ($httpServer !== null) {
        $httpServer->stop();
    }
}

/**
 * Runs real PHP 8.4 Fibers in an isolated child process so peak PHP memory is exact.
 *
 * @return array{jobs: int, delay_ms: int, wall_ms: float, cpu_total_ms: float, peak_php_mem_mb: float, bytes_per_job: int}
 */
function runPhpFibersChild(string $root, int $count, int $delayMs): array
{
    $code = <<<'PHP'
$count = (int) $argv[1];
$delayMs = (int) $argv[2];
$memBefore = memory_get_usage(true);
$ru0 = getrusage();
$startNs = hrtime(true);

$fibers = [];
$deadlines = [];
$delaySec = $delayMs / 1000.0;

for ($i = 0; $i < $count; $i++) {
    $fiber = new Fiber(static function (int $idx, int $d): int {
        Fiber::suspend();
        return (($idx * 2654435761) & 0xFFFFFFFF) ^ $d;
    });
    $fiber->start($i, $delayMs);
    $fibers[$i] = $fiber;
    $deadlines[$i] = microtime(true) + $delaySec;
}

$checksum = 0;
$remaining = $count;
while ($remaining > 0) {
    $now = microtime(true);
    $nextWake = null;
    foreach ($fibers as $i => $fiber) {
        if ($now >= $deadlines[$i]) {
            $fiber->resume();
            $checksum += (int) $fiber->getReturn();
            unset($fibers[$i], $deadlines[$i]);
            $remaining--;
        } elseif ($nextWake === null || $deadlines[$i] < $nextWake) {
            $nextWake = $deadlines[$i];
        }
    }
    if ($remaining > 0 && $nextWake !== null) {
        $sleepUs = (int) max(500, min(10_000, ($nextWake - microtime(true)) * 1_000_000));
        usleep($sleepUs);
    }
}

$wallMs = (hrtime(true) - $startNs) / 1_000_000.0;
$ru1 = getrusage();
$cpuUser = (($ru1['ru_utime.tv_sec'] - $ru0['ru_utime.tv_sec']) * 1000.0) + (($ru1['ru_utime.tv_usec'] - $ru0['ru_utime.tv_usec']) / 1000.0);
$cpuSys = (($ru1['ru_stime.tv_sec'] - $ru0['ru_stime.tv_sec']) * 1000.0) + (($ru1['ru_stime.tv_usec'] - $ru0['ru_stime.tv_usec']) / 1000.0);
$peakBytes = memory_get_peak_usage(true);
$deltaBytes = max(0, $peakBytes - $memBefore);

echo json_encode([
    'jobs' => $count,
    'delay_ms' => $delayMs,
    'wall_ms' => round($wallMs, 3),
    'cpu_total_ms' => round(max(0.0, $cpuUser + $cpuSys), 3),
    'peak_php_mem_mb' => round($peakBytes / (1024 * 1024), 2),
    'bytes_per_job' => (int) round($deltaBytes / $count),
    'checksum' => $checksum,
], JSON_THROW_ON_ERROR);
PHP;

    $proc = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=512M', '-r', $code, '--', (string) $count, (string) $delayMs],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );
    if (! is_resource($proc)) {
        throw new RuntimeException('Failed to spawn PHP Fiber benchmark child.');
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    if ($exit !== 0) {
        throw new RuntimeException("PHP Fiber benchmark failed (exit {$exit}): {$stderr}");
    }

    /** @var array{jobs: int, delay_ms: int, wall_ms: float, cpu_total_ms: float, peak_php_mem_mb: float, bytes_per_job: int} $decoded */
    $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

/**
 * @return array{count: int, wall_ms: float, php_cpu_ms: float, ok: int}
 */
function benchPhpCurlSequential(string $baseUrl, int $count, int $delayMs): array
{
    $cpuStart = readProcessCpuMs();
    $startNs = hrtime(true);
    $ok = 0;

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_NOPROXY, '*');
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    for ($i = 1; $i <= $count; $i++) {
        curl_setopt($ch, CURLOPT_URL, "{$baseUrl}/delay/{$delayMs}/seq-{$i}");
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body !== false && $status === 200) {
            $ok++;
        }
    }

    $wallMs = (hrtime(true) - $startNs) / 1_000_000.0;
    $cpuMs = max(0.0, readProcessCpuMs() - $cpuStart);

    return [
        'count' => $count,
        'wall_ms' => round($wallMs, 3),
        'php_cpu_ms' => round($cpuMs, 3),
        'ok' => $ok,
    ];
}

/**
 * Benchmarks PHP curl_multi (the exact transport Laravel's Http::pool() uses).
 *
 * @return array{count: int, wall_ms: float, php_cpu_ms: float, ok: int}
 */
function benchPhpCurlMulti(string $baseUrl, int $count, int $delayMs): array
{
    $cpuStart = readProcessCpuMs();
    $startNs = hrtime(true);

    $mh = curl_multi_init();
    $handles = [];

    for ($i = 1; $i <= $count; $i++) {
        $ch = curl_init("{$baseUrl}/delay/{$delayMs}/cm-{$i}");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_NOPROXY, '*');
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }

    do {
        $status = curl_multi_exec($mh, $active);
        if ($active > 0) {
            curl_multi_select($mh, 0.05);
        }
    } while ($active > 0 && $status === CURLM_OK);

    $ok = 0;
    foreach ($handles as $ch) {
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code === 200) {
            $ok++;
        }
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);

    $wallMs = (hrtime(true) - $startNs) / 1_000_000.0;
    $cpuMs = max(0.0, readProcessCpuMs() - $cpuStart);

    return [
        'count' => $count,
        'wall_ms' => round($wallMs, 3),
        'php_cpu_ms' => round($cpuMs, 3),
        'ok' => $ok,
    ];
}

/**
 * @return array{count: int, wall_ms: float, sidecar_wall_ms: float, php_cpu_ms: float, ok: int}
 */
function benchLaravelRustHttp(
    LaravelRustHttpClient $client,
    string $baseUrl,
    int $count,
    int $delayMs,
    int $maxConcurrency,
): array {
    $requests = [];
    for ($i = 1; $i <= $count; $i++) {
        $requests[] = HttpBatchRequest::get("rust-{$i}", "{$baseUrl}/delay/{$delayMs}/r-{$i}", [], 10_000);
    }

    $cpuStart = readProcessCpuMs();
    $startNs = hrtime(true);
    $result = $client->sendBatch($requests, $maxConcurrency);
    $wallMs = (hrtime(true) - $startNs) / 1_000_000.0;
    $cpuMs = max(0.0, readProcessCpuMs() - $cpuStart);

    $ok = 0;
    foreach ($result->responses as $response) {
        if ($response->successful()) {
            $ok++;
        }
    }

    return [
        'count' => $count,
        'wall_ms' => round($wallMs, 3),
        'sidecar_wall_ms' => round($result->totalDurationMs, 3),
        'php_cpu_ms' => round($cpuMs, 3),
        'ok' => $ok,
    ];
}

/**
 * @param  Closure(): array{count: int, wall_ms: float, php_cpu_ms: float, ok: int}  $fn
 * @return array{batches: int, total_requests: int, total_wall_ms: float, mean_batch_wall_ms: float, total_php_cpu_ms: float, total_ok: int}
 */
function benchRepeatedBatches(int $batches, Closure $fn): array
{
    $totalWall = 0.0;
    $totalCpu = 0.0;
    $totalRequests = 0;
    $totalOk = 0;

    for ($b = 0; $b < $batches; $b++) {
        $res = $fn();
        $totalWall += $res['wall_ms'];
        $totalCpu += $res['php_cpu_ms'];
        $totalRequests += $res['count'];
        $totalOk += $res['ok'];
    }

    return [
        'batches' => $batches,
        'total_requests' => $totalRequests,
        'total_wall_ms' => round($totalWall, 3),
        'mean_batch_wall_ms' => round($totalWall / $batches, 3),
        'total_php_cpu_ms' => round($totalCpu, 3),
        'total_ok' => $totalOk,
    ];
}

function readProcessCpuMs(): float
{
    $ru = getrusage();

    return (($ru['ru_utime.tv_sec'] + $ru['ru_stime.tv_sec']) * 1000.0)
        + (($ru['ru_utime.tv_usec'] + $ru['ru_stime.tv_usec']) / 1000.0);
}
