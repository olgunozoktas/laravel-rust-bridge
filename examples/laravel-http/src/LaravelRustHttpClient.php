<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp;

use InvalidArgumentException;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResult;

final class LaravelRustHttpClient implements ConcurrentHttpClient
{
    public function __construct(
        private readonly SidecarTransportInterface $transport,
        private readonly int $defaultMaxConcurrency = 16,
    ) {}

    public function sendBatch(array $requests, ?int $maxConcurrency = null): HttpBatchResult
    {
        if ($requests === []) {
            throw new InvalidArgumentException('At least one HttpBatchRequest is required.');
        }

        if (count($requests) > 1024) {
            throw new InvalidArgumentException(
                sprintf('Batch contains %d requests, exceeding maximum of 1024.', count($requests)),
            );
        }

        $seenKeys = [];
        $serialized = [];
        $allSafeReadOnly = true;

        foreach ($requests as $request) {
            if (! $request instanceof HttpBatchRequest) {
                throw new InvalidArgumentException('Every batch item must be an instance of HttpBatchRequest.');
            }

            if (isset($seenKeys[$request->key])) {
                throw new InvalidArgumentException(sprintf('Duplicate request key "%s" in batch.', $request->key));
            }

            if (trim($request->url) === '' || preg_match('/[\x00-\x1F\x7F]/', $request->url) === 1) {
                throw new InvalidArgumentException(
                    sprintf('Request "%s" URL contains invalid control characters.', $request->key),
                );
            }

            $scheme = strtolower((string) parse_url($request->url, PHP_URL_SCHEME));
            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new InvalidArgumentException(
                    sprintf('Request "%s" URL must use http or https scheme.', $request->key),
                );
            }

            if (trim($request->method) === '' || preg_match('/[\r\n\0]/', $request->method) === 1) {
                throw new InvalidArgumentException(
                    sprintf('Request "%s" method is invalid or contains control characters.', $request->key),
                );
            }

            if ($request->contentType !== null && preg_match('/[\r\n\0]/', $request->contentType) === 1) {
                throw new InvalidArgumentException(
                    sprintf('Request "%s" contentType contains invalid control characters.', $request->key),
                );
            }

            $headerContentType = null;
            foreach ($request->headers as $name => $value) {
                $headerName = (string) $name;
                $headerValue = (string) $value;
                if (trim($headerName) === '' || preg_match('/[\r\n\0]/', $headerName) === 1 || preg_match('/[\r\n\0]/', $headerValue) === 1) {
                    throw new InvalidArgumentException(
                        sprintf('Request "%s" header "%s" contains invalid control characters.', $request->key, $headerName),
                    );
                }

                if (strcasecmp($headerName, 'content-type') === 0) {
                    if ($headerContentType !== null) {
                        throw new InvalidArgumentException(
                            sprintf('Request "%s" contains duplicate Content-Type headers.', $request->key),
                        );
                    }
                    $headerContentType = $headerValue;
                }
            }

            if (
                $request->contentType !== null
                && $headerContentType !== null
                && strcasecmp(trim($request->contentType), trim($headerContentType)) !== 0
            ) {
                throw new InvalidArgumentException(
                    sprintf('Request "%s" contains conflicting Content-Type headers.', $request->key),
                );
            }

            if (! in_array(strtoupper(trim($request->method)), ['GET', 'HEAD', 'OPTIONS'], true)) {
                $allSafeReadOnly = false;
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
        ], idempotent: $allSafeReadOnly);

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
        return $this->transport->call('system', 'health', [], idempotent: true);
    }
}
