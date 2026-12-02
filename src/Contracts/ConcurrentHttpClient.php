<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Contracts;

use Olgun\RustBridge\Data\HttpBatchRequest;
use Olgun\RustBridge\Data\HttpBatchResult;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

interface ConcurrentHttpClient
{
    /**
     * Executes multiple outgoing HTTP requests concurrently through the first-party
     * Laravel Rust HTTP client running in the long-lived Tokio sidecar process.
     *
     * @param  list<HttpBatchRequest>  $requests
     *
     * @throws SidecarTransportException
     */
    public function sendBatch(array $requests, ?int $maxConcurrency = null): HttpBatchResult;

    /**
     * Queries the sidecar daemon health and loaded module inventory.
     *
     * @return array<string, mixed>
     *
     * @throws SidecarTransportException
     */
    public function health(): array;
}
