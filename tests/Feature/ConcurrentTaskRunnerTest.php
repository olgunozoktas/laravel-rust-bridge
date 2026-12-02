<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

it('runs 25,000 concurrent async jobs through the Tokio sidecar from Laravel DI', function (): void {
    $root = dirname(__DIR__, 2);
    $sidecarBinary = $root.'/target/release/laravel-rust-async-fanout-sidecar';

    if (! is_file($sidecarBinary)) {
        $this->markTestSkipped('Build the sidecar first with `cargo build --release -p laravel-rust-async-fanout-sidecar`.');
    }

    $sidecar = ProcessHelper::startAndWaitReady([
        $sidecarBinary,
        '--listen',
        'tcp://127.0.0.1:0',
    ]);

    try {
        config()->set('rust_bridge.sidecar.endpoint', $sidecar->readyEndpoint);
        $this->app->forgetInstance(SidecarTransport::class);
        $this->app->forgetInstance(ConcurrentTaskRunner::class);

        /** @var ConcurrentTaskRunner $runner */
        $runner = $this->app->make(ConcurrentTaskRunner::class);
        $report = $runner->runSimulatedIoJobs(count: 25_000, delayMs: 80);

        // Sequential equivalent is 25,000 * 80ms = 2,000,000ms (33.3 minutes).
        expect($report->completedJobs)->toBe(25_000)
            ->and($report->delayMs)->toBe(80)
            ->and($report->wallMs)->toBeLessThan(1500.0)
            ->and($report->effectiveSpeedupX)->toBeGreaterThan(1000.0)
            ->and($report->rssPeakMb)->toBeGreaterThan(0.0);
    } finally {
        $sidecar->stop();
    }
});

it('rejects out-of-range task counts and delays', function (): void {
    /** @var ConcurrentTaskRunner $runner */
    $runner = $this->app->make(ConcurrentTaskRunner::class);

    expect(fn () => $runner->runSimulatedIoJobs(0, 100))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $runner->runSimulatedIoJobs(300_000, 100))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $runner->runSimulatedIoJobs(10, 0))->toThrow(InvalidArgumentException::class);
});
