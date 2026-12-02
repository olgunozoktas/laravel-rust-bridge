<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

use InvalidArgumentException;
use Olgun\RustBridge\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Data\HttpBatchRequest;
use Olgun\RustBridge\Data\HttpBatchResponse;
use Olgun\RustBridge\Data\HttpBatchResult;

final class LaravelRustHttpClient implements ConcurrentHttpClient
{
    public function __construct(
        private readonly SidecarTransport $transport,
        private readonly int $defaultMaxConcurrency = 16,
    ) {}

    public function sendBatch(array $requests, ?int $maxConcurrency = null): HttpBatchResult
    {
        if ($requests === []) {
            throw new InvalidArgumentException('At least one HttpBatchRequest is required.');
        }

        $seenKeys = [];
        $serialized = [];

        foreach ($requests as $request) {
            if (! $request instanceof HttpBatchRequest) {
                throw new InvalidArgumentException('Every batch item must be an instance of HttpBatchRequest.');
            }

            if (isset($seenKeys[$request->key])) {
                throw new InvalidArgumentException(sprintf('Duplicate request key "%s" in batch.', $request->key));
            }

            $seenKeys[$request->key] = true;
            $serialized[] = $request->toPayload();
        }

        $concurrency = $maxConcurrency ?? $this->defaultMaxConcurrency;
        if ($concurrency <= 0 || $concurrency > 1024) {
            throw new InvalidArgumentException(
                sprintf('Invalid maxConcurrency %d: expected an integer between 1 and 1024.', $concurrency),
            );
        }

        $result = $this->transport->call('laravel-http', 'send_batch', [
            'requests' => $serialized,
            'max_concurrency' => $concurrency,
        ]);

        $rawResponses = is_array($result['responses'] ?? null) ? $result['responses'] : [];
        $responses = [];

        foreach ($rawResponses as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $response = HttpBatchResponse::fromPayload($entry);
            $responses[$response->key] = $response;
        }

        return new HttpBatchResult(
            responses: $responses,
            totalDurationMs: (float) ($result['total_duration_ms'] ?? 0.0),
            crateName: (string) ($result['crate_name'] ?? 'laravel-rust'),
            crateVersion: (string) ($result['crate_version'] ?? 'unknown'),
        );
    }

    public function health(): array
    {
        return $this->transport->call('system', 'health');
    }
}
