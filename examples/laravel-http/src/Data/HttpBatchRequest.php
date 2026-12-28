<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp\Data;

use InvalidArgumentException;
use JsonException;

final readonly class HttpBatchRequest
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $key,
        public string $url,
        public string $method = 'GET',
        public array $headers = [],
        public ?string $body = null,
        public ?string $contentType = null,
        public ?int $timeoutMs = null,
    ) {
        if (trim($this->key) === '') {
            throw new InvalidArgumentException('HttpBatchRequest key cannot be empty.');
        }

        if (trim($this->url) === '') {
            throw new InvalidArgumentException(sprintf('HttpBatchRequest "%s" URL cannot be empty.', $this->key));
        }

        if (trim($this->method) === '' || preg_match('/[\r\n\0]/', $this->method) === 1) {
            throw new InvalidArgumentException(sprintf('HttpBatchRequest "%s" method is invalid or contains control characters.', $this->key));
        }

        if ($this->contentType !== null && preg_match('/[\r\n\0]/', $this->contentType) === 1) {
            throw new InvalidArgumentException(sprintf('HttpBatchRequest "%s" contentType contains invalid control characters.', $this->key));
        }

        foreach ($this->headers as $name => $value) {
            if (trim((string) $name) === '' || preg_match('/[\r\n\0]/', (string) $name) === 1 || preg_match('/[\r\n\0]/', (string) $value) === 1) {
                throw new InvalidArgumentException(sprintf('HttpBatchRequest "%s" header "%s" contains invalid control characters.', $this->key, (string) $name));
            }
        }

        if ($this->timeoutMs !== null && $this->timeoutMs <= 0) {
            throw new InvalidArgumentException(sprintf('HttpBatchRequest "%s" timeoutMs must be positive.', $this->key));
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function get(string $key, string $url, array $headers = [], ?int $timeoutMs = null): self
    {
        return new self(
            key: $key,
            url: $url,
            method: 'GET',
            headers: $headers,
            timeoutMs: $timeoutMs,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     *
     * @throws JsonException
     */
    public static function postJson(
        string $key,
        string $url,
        array $payload,
        array $headers = [],
        ?int $timeoutMs = null,
    ): self {
        return new self(
            key: $key,
            url: $url,
            method: 'POST',
            headers: $headers,
            body: json_encode($payload, JSON_THROW_ON_ERROR),
            contentType: 'application/json',
            timeoutMs: $timeoutMs,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'key' => $this->key,
            'method' => strtoupper($this->method),
            'url' => $this->url,
            'headers' => $this->headers === [] ? (object) [] : $this->headers,
        ];

        if ($this->body !== null) {
            $payload['body'] = $this->body;
        }

        if ($this->contentType !== null) {
            $payload['content_type'] = $this->contentType;
        }

        if ($this->timeoutMs !== null) {
            $payload['timeout_ms'] = $this->timeoutMs;
        }

        return $payload;
    }
}
