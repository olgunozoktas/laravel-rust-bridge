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
        #[\SensitiveParameter]
        public string $url,
        public string $method = 'GET',
        #[\SensitiveParameter]
        public array $headers = [],
        #[\SensitiveParameter]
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

        if (preg_match('/[\x00-\x1F\x7F]/', $this->url) === 1) {
            throw new InvalidArgumentException(sprintf('HttpBatchRequest "%s" URL contains invalid control characters.', $this->key));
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
    public static function get(
        string $key,
        #[\SensitiveParameter]
        string $url,
        #[\SensitiveParameter]
        array $headers = [],
        ?int $timeoutMs = null,
    ): self {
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
        #[\SensitiveParameter]
        string $url,
        #[\SensitiveParameter]
        array $payload,
        #[\SensitiveParameter]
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
     * Redacts URL credentials and sensitive header values in dumps, logs, and error trackers.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $redactedHeaders = [];
        foreach ($this->headers as $name => $value) {
            $nameStr = (string) $name;
            $redactedHeaders[$nameStr] = self::isSensitiveHeaderName($nameStr) ? '[REDACTED]' : $value;
        }

        return [
            'key' => $this->key,
            'url' => self::redactUrlCredentials($this->url),
            'method' => $this->method,
            'headers' => $redactedHeaders,
            'body' => $this->body,
            'contentType' => $this->contentType,
            'timeoutMs' => $this->timeoutMs,
        ];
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

    public static function isSensitiveHeaderName(string $name): bool
    {
        $lower = strtolower($name);

        return in_array($lower, ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-api-key'], true)
            || str_contains($lower, 'token')
            || str_contains($lower, 'secret')
            || str_contains($lower, 'key');
    }

    public static function redactUrlCredentials(string $url): string
    {
        $result = $url;
        $cursor = 0;

        while (($sepPos = strpos($result, '://', $cursor)) !== false) {
            $authStart = $sepPos + 3;
            [$segmentEnd, $hasMalformedSepInUserinfo] = self::authorityScanBound($result, $authStart);
            $segment = substr($result, $authStart, $segmentEnd - $authStart);
            $segmentLen = strlen($segment);

            $delimRel = strcspn($segment, "/?# \t\r\n\0\x0B\x0C");
            $authority = substr($segment, 0, $delimRel);
            $atRel = strrpos($authority, '@');

            // Detect embedded CR/LF splitting userinfo (e.g. `https://alice:pa\r\nss@example.com/v1`,
            // `https://alice:p@ss\r\nword@example.com/v1`, or `https://alice:8080\r\npw@example.com/v1`)
            // without crossing into unrelated multiline prose like `\ncontact ops@example.com`.
            $crlfAtRel = false;
            if ($delimRel < $segmentLen && ($segment[$delimRel] === "\r" || $segment[$delimRel] === "\n")) {
                $contEnd = self::crlfAuthorityContinuationEnd($segment, $delimRel, $segmentLen);
                if ($contEnd !== null) {
                    $crlfAtRel = strrpos(substr($segment, 0, $contEnd), '@');
                }
            }

            if ($hasMalformedSepInUserinfo) {
                $tokenEnd = strcspn($segment, " \t\r\n\v\f");
                if ($tokenEnd < $segmentLen && ($segment[$tokenEnd] === "\r" || $segment[$tokenEnd] === "\n")) {
                    $contEnd = self::crlfAuthorityContinuationEnd($segment, $tokenEnd, $segmentLen);
                    if ($contEnd !== null) {
                        $tokenEnd = $contEnd;
                    }
                }
                $tokenAt = strrpos(substr($segment, 0, $tokenEnd), '@');
                $atRel = $tokenAt !== false ? $tokenAt : strrpos($segment, '@');
            } elseif ($crlfAtRel !== false) {
                $atRel = $crlfAtRel;
            } elseif ($atRel === false) {
                $lineSegment = substr($segment, 0, strcspn($segment, "\r\n"));
                $rawAt = strrpos($lineSegment, '@');
                if ($rawAt !== false) {
                    // Locate the inner scheme immediately preceding `$sepPos` so `@parse_url()` inspects
                    // only this inner URL slice (never an outer chained URL).
                    $schemeStart = $sepPos;
                    while ($schemeStart > $cursor) {
                        $ch = $result[$schemeStart - 1];
                        if (ctype_alnum($ch) || $ch === '+' || $ch === '-' || $ch === '.') {
                            $schemeStart--;
                        } else {
                            break;
                        }
                    }

                    $innerUrl = substr($result, $schemeStart, $segmentEnd - $schemeStart);
                    $parsed = @parse_url($innerUrl);
                    if ($parsed === false
                        || ! isset($parsed['host'])
                        || isset($parsed['user'])
                        || isset($parsed['pass'])) {
                        $atRel = $rawAt;
                    }
                }
            }

            if ($atRel !== false) {
                $result = substr($result, 0, $authStart).substr($result, $authStart + $atRel + 1);
                $cursor = $authStart;
            } else {
                $cursor = $authStart + $delimRel;
            }
        }

        return $result;
    }

    /**
     * If `\r`/`\n` at `$nlPos` splits an embedded URL authority (rather than starting a separate
     * prose line such as `\ncontact ops@example.com`), returns the exclusive end offset of the
     * authority continuation containing `@`.
     */
    private static function crlfAuthorityContinuationEnd(string $text, int $nlPos, int $limit): ?int
    {
        $idx = $nlPos;
        $sawAt = false;
        $end = $nlPos;

        while ($idx < $limit) {
            $ch = $text[$idx];
            if ($ch === "\r" || $ch === "\n") {
                $idx++;

                continue;
            }

            if ($ch === ' ' || $ch === "\t") {
                break;
            }

            if ($ch === '/' || $ch === '?' || $ch === '#') {
                if ($sawAt) {
                    break;
                }
                $idx++;
                $end = $idx;

                continue;
            }

            if ($idx + 3 <= $limit && substr($text, $idx, 3) === '://') {
                $idx += 3;
                $end = $idx;

                continue;
            }

            if ($ch === '@') {
                $sawAt = true;
            }

            $idx++;
            $end = $idx;
        }

        return $sawAt ? $end : null;
    }

    /**
     * Computes the exclusive end offset for scanning an authority after `://`, along with whether
     * a nested `://` was treated as malformed userinfo rather than a separate chained URL.
     *
     * @return array{0: int, 1: bool}
     */
    private static function authorityScanBound(string $result, int $authStart): array
    {
        $len = strlen($result);
        $lineEnd = $authStart + strcspn($result, "\r\n", $authStart);
        if ($lineEnd < $len) {
            $contEnd = self::crlfAuthorityContinuationEnd($result, $lineEnd, $len);
            if ($contEnd !== null) {
                $lineEnd = $contEnd;
            }
        }
        $searchFrom = $authStart;
        $firstSep = null;
        $skippedMalformedSep = false;
        $candidateEnd = $len;

        while (($nextSep = strpos($result, '://', $searchFrom)) !== false) {
            $firstSep ??= $nextSep;

            if ($nextSep >= $lineEnd) {
                $candidateEnd = $skippedMalformedSep ? $lineEnd : $nextSep;
                break;
            }

            $between = substr($result, $searchFrom, $nextSep - $searchFrom);
            if (strcspn($between, "/?# \t\r\n\v\f") < strlen($between)) {
                $candidateEnd = $nextSep;
                break;
            }

            $atAfter = strpos($result, '@', $nextSep + 3);
            if ($atAfter === false || $atAfter >= $lineEnd) {
                $candidateEnd = $nextSep;
                break;
            }

            $skippedMalformedSep = true;
            $searchFrom = $nextSep + 3;
            $candidateEnd = $lineEnd;
        }

        if ($skippedMalformedSep) {
            if (strpos(substr($result, $authStart, $candidateEnd - $authStart), '@') !== false) {
                return [$candidateEnd, true];
            }

            return [$firstSep ?? $len, false];
        }

        return [$candidateEnd, false];
    }
}
