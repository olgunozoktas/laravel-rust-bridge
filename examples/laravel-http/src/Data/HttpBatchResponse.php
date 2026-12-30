<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp\Data;

use JsonException;

final readonly class HttpBatchResponse
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, list<string>>  $headerValues
     */
    public function __construct(
        public string $key,
        public bool $ok,
        public ?int $status,
        #[\SensitiveParameter]
        public string $url,
        #[\SensitiveParameter]
        public array $headers,
        #[\SensitiveParameter]
        public ?string $body,
        public ?string $errorKind,
        #[\SensitiveParameter]
        public ?string $errorMessage,
        public float $durationMs,
        #[\SensitiveParameter]
        public array $headerValues = [],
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

        $rawHeaderValues = is_array($payload['header_values'] ?? null) ? $payload['header_values'] : [];
        $headerValues = [];
        foreach ($rawHeaderValues as $name => $values) {
            if (! is_string($name) || ! is_array($values)) {
                continue;
            }
            $list = [];
            foreach ($values as $entry) {
                if (is_scalar($entry)) {
                    $list[] = (string) $entry;
                }
            }
            if ($list !== []) {
                $headerValues[$name] = $list;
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
            headerValues: $headerValues,
        );
    }

    /**
     * Returns all response header values for `$name` (case-insensitive), preserving repeated headers
     * such as `Set-Cookie`, `Link`, and `Vary`.
     *
     * @return list<string>
     */
    public function headerValues(string $name): array
    {
        $needle = strtolower($name);
        foreach ($this->headerValues as $headerName => $values) {
            if (strtolower($headerName) === $needle) {
                return $values;
            }
        }

        foreach ($this->headers as $headerName => $value) {
            if (strtolower($headerName) === $needle) {
                return [$value];
            }
        }

        return [];
    }

    public function successful(): bool
    {
        return $this->ok && $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /**
     * Redacts URL credentials, sensitive response header values, and response bodies in dumps, logs, and error trackers.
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

        $redactedHeaderValues = [];
        foreach ($this->headerValues as $name => $values) {
            $nameStr = (string) $name;
            $redactedHeaderValues[$nameStr] = HttpBatchRequest::isSensitiveHeaderName($nameStr)
                ? array_fill(0, count($values), '[REDACTED]')
                : $values;
        }

        return [
            'key' => $this->key,
            'ok' => $this->ok,
            'status' => $this->status,
            'url' => HttpBatchRequest::redactUrlCredentials($this->url),
            'headers' => $redactedHeaders,
            'headerValues' => $redactedHeaderValues,
            'body' => $this->body !== null ? '[REDACTED]' : null,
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
