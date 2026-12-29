<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp\Data;

use JsonException;

final readonly class HttpBatchResponse
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $key,
        public bool $ok,
        public ?int $status,
        #[\SensitiveParameter]
        public string $url,
        #[\SensitiveParameter]
        public array $headers,
        public ?string $body,
        public ?string $errorKind,
        public ?string $errorMessage,
        public float $durationMs,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(
        #[\SensitiveParameter]
        array $payload,
    ): self {
        $rawHeaders = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
        $headers = [];
        foreach ($rawHeaders as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[$name] = (string) $value;
            }
        }

        return new self(
            key: (string) ($payload['key'] ?? ''),
            ok: (bool) ($payload['ok'] ?? false),
            status: isset($payload['status']) ? (int) $payload['status'] : null,
            url: (string) ($payload['url'] ?? ''),
            headers: $headers,
            body: isset($payload['body']) ? (string) $payload['body'] : null,
            errorKind: isset($payload['error_kind']) ? (string) $payload['error_kind'] : null,
            errorMessage: isset($payload['error_message']) ? (string) $payload['error_message'] : null,
            durationMs: (float) ($payload['duration_ms'] ?? 0.0),
        );
    }

    public function successful(): bool
    {
        return $this->ok && $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /**
     * Redacts URL credentials and sensitive response header values in dumps, logs, and error trackers.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $redactedHeaders = [];
        foreach ($this->headers as $name => $value) {
            $nameStr = (string) $name;
            $redactedHeaders[$nameStr] = HttpBatchRequest::isSensitiveHeaderName($nameStr) ? '[REDACTED]' : $value;
        }

        return [
            'key' => $this->key,
            'ok' => $this->ok,
            'status' => $this->status,
            'url' => HttpBatchRequest::redactUrlCredentials($this->url),
            'headers' => $redactedHeaders,
            'body' => $this->body,
            'errorKind' => $this->errorKind,
            'errorMessage' => $this->errorMessage !== null
                ? HttpBatchRequest::redactUrlCredentials($this->errorMessage)
                : null,
            'durationMs' => $this->durationMs,
        ];
    }

    /**
     * @throws JsonException
     */
    public function json(): mixed
    {
        if ($this->body === null) {
            return null;
        }

        return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }
}
