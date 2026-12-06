<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\AsyncFanout\Data\ConcurrentTaskReport;
use Olgun\RustBridge\Examples\AsyncFanout\TokioConcurrentTaskRunner;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

it('reads every field of a fanout report and casts numeric strings', function (): void {
    $report = ConcurrentTaskReport::fromPayload([
        'completed_jobs' => '100',
        'delay_ms' => 5,
        'wall_ms' => 6.5,
        'sequential_equivalent_ms' => 500,
        'effective_speedup_x' => 76.9,
        'jobs_per_second' => '15384.6',
        'cpu_user_ms' => 1.25,
        'cpu_sys_ms' => 0.75,
        'cpu_total_ms' => 2.0,
        'rss_before_mb' => 2.5,
        'rss_peak_mb' => 3.0,
        'rss_after_mb' => 2.75,
        'checksum' => 4950,
    ]);

    expect($report->completedJobs)->toBe(100)
        ->and($report->delayMs)->toBe(5)
        ->and($report->wallMs)->toBe(6.5)
        ->and($report->sequentialEquivalentMs)->toBe(500.0)
        ->and($report->effectiveSpeedupX)->toBe(76.9)
        ->and($report->jobsPerSecond)->toBe(15384.6)
        ->and($report->cpuTotalMs)->toBe(2.0)
        ->and($report->rssPeakMb)->toBe(3.0)
        ->and($report->rssAfterMb)->toBe(2.75)
        ->and($report->checksum)->toBe(4950);
});

it('fills a fanout report with zeros when the payload has no fields', function (): void {
    $report = ConcurrentTaskReport::fromPayload([]);

    expect($report->completedJobs)->toBe(0)
        ->and($report->wallMs)->toBe(0.0)
        ->and($report->cpuUserMs)->toBe(0.0)
        ->and($report->cpuSysMs)->toBe(0.0)
        ->and($report->rssBeforeMb)->toBe(0.0)
        ->and($report->checksum)->toBe(0);
});

it('sends async-fanout.run_simulated_jobs as an idempotent call at the range limits', function (int $count, int $delay): void {
    $transport = new RecordingTransport([['completed_jobs' => $count, 'delay_ms' => $delay]]);

    $report = (new TokioConcurrentTaskRunner($transport))->runSimulatedIoJobs($count, $delay);

    expect($report->completedJobs)->toBe($count)
        ->and($transport->calls)->toBe([[
            'module' => 'async-fanout',
            'action' => 'run_simulated_jobs',
            'payload' => ['count' => $count, 'delay_ms' => $delay],
            'idempotent' => true,
        ]]);
})->with([
    'lowest' => [1, 1],
    'highest' => [250_000, 60_000],
]);

it('names the limit when a fanout count or delay is out of range', function (int $count, int $delay, string $reason): void {
    $transport = new RecordingTransport;

    expect(fn () => (new TokioConcurrentTaskRunner($transport))->runSimulatedIoJobs($count, $delay))
        ->toThrow(InvalidArgumentException::class, $reason);
    expect($transport->calls)->toBe([]);
})->with([
    'count 250001' => [250_001, 10, 'Job count 250001 must be between 1 and 250000.'],
    'count -1' => [-1, 10, 'Job count -1 must be between 1 and 250000.'],
    'delay 60001' => [10, 60_001, 'Delay 60001 ms must be between 1 and 60000.'],
    'delay 0' => [10, 0, 'Delay 0 ms must be between 1 and 60000.'],
]);
