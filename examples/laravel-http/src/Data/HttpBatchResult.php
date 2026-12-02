<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp\Data;

final readonly class HttpBatchResult
{
    /**
     * @param  array<string, HttpBatchResponse>  $responses
     */
    public function __construct(
        public array $responses,
        public float $totalDurationMs,
        public string $crateName,
        public string $crateVersion,
    ) {}

    public function get(string $key): ?HttpBatchResponse
    {
        return $this->responses[$key] ?? null;
    }

    public function allSuccessful(): bool
    {
        foreach ($this->responses as $response) {
            if (! $response->successful()) {
                return false;
            }
        }

        return true;
    }
}
