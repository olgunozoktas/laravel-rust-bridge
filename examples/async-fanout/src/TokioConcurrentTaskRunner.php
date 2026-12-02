<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\AsyncFanout;

use InvalidArgumentException;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\AsyncFanout\Contracts\ConcurrentTaskRunner;
use Olgun\RustBridge\Examples\AsyncFanout\Data\ConcurrentTaskReport;

final class TokioConcurrentTaskRunner implements ConcurrentTaskRunner
{
    public function __construct(
        private readonly SidecarTransportInterface $transport,
    ) {}

    public function runSimulatedIoJobs(int $count, int $delayMs = 1000): ConcurrentTaskReport
    {
        if ($count < 1 || $count > 250_000) {
            throw new InvalidArgumentException(
                sprintf('Job count %d must be between 1 and 250000.', $count),
            );
        }

        if ($delayMs < 1 || $delayMs > 60_000) {
            throw new InvalidArgumentException(
                sprintf('Delay %d ms must be between 1 and 60000.', $delayMs),
            );
        }

        $result = $this->transport->call('async-fanout', 'run_simulated_jobs', [
            'count' => $count,
            'delay_ms' => $delayMs,
        ], idempotent: true);

        return ConcurrentTaskReport::fromPayload($result);
    }
}
