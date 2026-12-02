<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\AsyncFanout\Contracts;

use Olgun\RustBridge\Examples\AsyncFanout\Data\ConcurrentTaskReport;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

interface ConcurrentTaskRunner
{
    /**
     * Spawns `count` concurrent async I/O wait tasks (for example 100,000 one-second jobs) inside
     * the long-lived Tokio sidecar and returns wall time, CPU time, and RSS memory telemetry.
     *
     * @throws SidecarTransportException
     */
    public function runSimulatedIoJobs(int $count, int $delayMs = 1000): ConcurrentTaskReport;
}
