<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\AsyncFanout\Data;

final readonly class ConcurrentTaskReport
{
    public function __construct(
        public int $completedJobs,
        public int $delayMs,
        public float $wallMs,
        public float $sequentialEquivalentMs,
        public float $effectiveSpeedupX,
        public float $jobsPerSecond,
        public float $cpuUserMs,
        public float $cpuSysMs,
        public float $cpuTotalMs,
        public float $rssBeforeMb,
        public float $rssPeakMb,
        public float $rssAfterMb,
        public int $checksum,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        return new self(
            completedJobs: (int) ($payload['completed_jobs'] ?? 0),
            delayMs: (int) ($payload['delay_ms'] ?? 0),
            wallMs: (float) ($payload['wall_ms'] ?? 0.0),
            sequentialEquivalentMs: (float) ($payload['sequential_equivalent_ms'] ?? 0.0),
            effectiveSpeedupX: (float) ($payload['effective_speedup_x'] ?? 0.0),
            jobsPerSecond: (float) ($payload['jobs_per_second'] ?? 0.0),
            cpuUserMs: (float) ($payload['cpu_user_ms'] ?? 0.0),
            cpuSysMs: (float) ($payload['cpu_sys_ms'] ?? 0.0),
            cpuTotalMs: (float) ($payload['cpu_total_ms'] ?? 0.0),
            rssBeforeMb: (float) ($payload['rss_before_mb'] ?? 0.0),
            rssPeakMb: (float) ($payload['rss_peak_mb'] ?? 0.0),
            rssAfterMb: (float) ($payload['rss_after_mb'] ?? 0.0),
            checksum: (int) ($payload['checksum'] ?? 0),
        );
    }
}
