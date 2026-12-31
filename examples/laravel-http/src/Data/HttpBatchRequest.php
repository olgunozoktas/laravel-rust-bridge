<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\LaravelHttp\Data;

use InvalidArgumentException;
use JsonException;

final readonly class HttpBatchRequest
{
    private const CONTROL_OR_WHITESPACE = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F \x7F";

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
     * Redacts URL credentials, sensitive header values, and request bodies in dumps, logs, and error trackers.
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
            'body' => $this->body !== null ? '[REDACTED]' : null,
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
            'method' => strtoupper(trim($this->method)),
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

            $tokenEndRel = strcspn($segment, self::CONTROL_OR_WHITESPACE);
            $delimRel = strcspn($segment, '/?#'.self::CONTROL_OR_WHITESPACE);
            $authority = substr($segment, 0, $delimRel);
            $atRel = strrpos($authority, '@');

            // Mirror Rust `policy.rs`: before accepting `@parse_url()` or the first whitespace boundary
            // as credential-free, detect whitespace/control-char/CRLF-split authority continuations
            // containing `@` (e.g. `https://alice:8080 pw@example.com/v1`,
            // `https://alice:8080 /secret@example.com/v1`, `https://alice:pa \r\nss@example.com/v1`,
            // `https://alice:8080 \nss@example.com/v1`) without crossing into unrelated prose.
            $token = substr($segment, 0, $tokenEndRel);
            $tokenHasPathDelim = $delimRel < $tokenEndRel;
            $allowCrlfSpaces = false;
            if (! $hasMalformedSepInUserinfo && str_contains($token, ':') && ! str_contains($token, '://')) {
                $schemeStartProbe = $sepPos;
                while ($schemeStartProbe > $cursor && self::isAsciiSchemeChar($result[$schemeStartProbe - 1])) {
                    $schemeStartProbe--;
                }
                $probeUrl = substr($result, $schemeStartProbe, ($authStart + $tokenEndRel) - $schemeStartProbe);
                $probeParsed = @parse_url($probeUrl);
                $allowCrlfSpaces = $probeParsed === false || ! isset($probeParsed['host']);
            }
            $trailingAuthorityEnd = null;
            if (! $tokenHasPathDelim && $tokenEndRel < $segmentLen) {
                $trailing = substr($segment, $tokenEndRel);
                $trailingLen = strlen($trailing);
                $nlRel = strcspn($trailing, "\r\n");
                $firstAt = null;
                $sameLineEnd = $nlRel;
                for ($idx = 0; $idx < $nlRel; $idx++) {
                    $ch = $trailing[$idx];
                    if ($ch === '@') {
                        $firstAt ??= $idx;
                    } elseif (($ch === '/' || $ch === '?' || $ch === '#') && $firstAt !== null) {
                        $sameLineEnd = $idx;
                        break;
                    }
                }
                if ($firstAt !== null) {
                    if (self::looksLikeTrailingUserinfo($token, substr($trailing, 0, $firstAt))) {
                        $trailingAuthorityEnd = $tokenEndRel + $sameLineEnd;
                    }
                } elseif ($nlRel < $trailingLen) {
                    $trailingAuthorityEnd = self::crlfAuthorityContinuationEnd(
                        $segment,
                        $tokenEndRel + $nlRel,
                        $segmentLen,
                        $allowCrlfSpaces,
                        $allowCrlfSpaces ? $token : null,
                    );
                }
            }

            $trailingAtRel = $trailingAuthorityEnd !== null
                ? strrpos(substr($segment, 0, $trailingAuthorityEnd), '@')
                : false;

            if ($hasMalformedSepInUserinfo) {
                $tokenEnd = $tokenEndRel;
                if ($trailingAuthorityEnd !== null && $trailingAuthorityEnd > $tokenEnd) {
                    $tokenEnd = $trailingAuthorityEnd;
                } elseif ($tokenEnd < $segmentLen && ($segment[$tokenEnd] === "\r" || $segment[$tokenEnd] === "\n")) {
                    $contEnd = self::crlfAuthorityContinuationEnd($segment, $tokenEnd, $segmentLen);
                    if ($contEnd !== null) {
                        $tokenEnd = $contEnd;
                    }
                }
                $tokenAt = strrpos(substr($segment, 0, $tokenEnd), '@');
                $atRel = $tokenAt !== false ? $tokenAt : strrpos($segment, '@');
            } elseif ($trailingAtRel !== false) {
                $atRel = $trailingAtRel;
            } elseif ($atRel === false) {
                $lineEndRel = strcspn($segment, "\r\n");
                $lineSegment = substr($segment, 0, $lineEndRel);
                $rawAt = strrpos($lineSegment, '@');
                if ($rawAt === false && $lineEndRel < $segmentLen) {
                    $contEnd = self::crlfAuthorityContinuationEnd(
                        $segment,
                        $lineEndRel,
                        $segmentLen,
                        $allowCrlfSpaces,
                        $allowCrlfSpaces ? $token : null,
                    );
                    if ($contEnd !== null) {
                        $rawAt = strrpos(substr($segment, 0, $contEnd), '@');
                    }
                }
                if ($rawAt !== false) {
                    // Locate the inner scheme immediately preceding `$sepPos` so `@parse_url()` inspects
                    // only this URL token (matching Rust `Url::parse(full_token)`) rather than bleeding
                    // into trailing prose such as `(contact ops@example.com for help)`.
                    $schemeStart = $sepPos;
                    while ($schemeStart > $cursor) {
                        $ch = $result[$schemeStart - 1];
                        if (self::isAsciiSchemeChar($ch)) {
                            $schemeStart--;
                        } else {
                            break;
                        }
                    }

                    $tokenUrl = substr($result, $schemeStart, ($authStart + $tokenEndRel) - $schemeStart);
                    $parsed = @parse_url($tokenUrl);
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
     *
     * Skips ASCII `\t` (`0x09`) alongside `\r`/`\n` to match WHATWG URL stripping while keeping
     * ASCII space (`' '`) as a prose boundary unless `$allowSpaces` is enabled for unparseable
     * `user:pass` tokens confirmed by `looksLikeTrailingUserinfo()`.
     */
    private static function crlfAuthorityContinuationEnd(
        string $text,
        int $nlPos,
        int $limit,
        bool $allowSpaces = false,
        ?string $tokenForProseCheck = null,
    ): ?int {
        $idx = $nlPos;
        $firstAt = null;
        $end = $nlPos;

        while ($idx < $limit) {
            $ch = $text[$idx];
            if ($ch === "\r" || $ch === "\n" || $ch === "\t") {
                $idx++;

                continue;
            }

            if ($ch === ' ') {
                if (! $allowSpaces || $firstAt !== null) {
                    break;
                }
                $idx++;
                $end = $idx;

                continue;
            }

            if ($ch === '/' || $ch === '?' || $ch === '#') {
                if ($firstAt !== null) {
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
                $firstAt ??= $idx;
            }

            $idx++;
            $end = $idx;
        }

        if ($firstAt === null) {
            return null;
        }

        if ($allowSpaces
            && $tokenForProseCheck !== null
            && ! self::looksLikeTrailingUserinfo($tokenForProseCheck, substr($text, $nlPos, $firstAt - $nlPos))) {
            return null;
        }

        return $end;
    }

    /**
     * Returns `true` when `$ch` is a valid ASCII RFC 3986 scheme continuation byte (`[A-Za-z0-9+.-]`).
     */
    private static function isAsciiSchemeChar(string $ch): bool
    {
        $ord = ord($ch);

        return ($ord >= 0x41 && $ord <= 0x5A)
            || ($ord >= 0x61 && $ord <= 0x7A)
            || ($ord >= 0x30 && $ord <= 0x39)
            || $ch === '+'
            || $ch === '-'
            || $ch === '.';
    }

    /**
     * Returns `true` when `$segment` ends with a non-empty valid RFC 3986 scheme token
     * (`[A-Za-z][A-Za-z0-9+.-]*`). Whitespace, control characters, digits, or punctuation
     * immediately preceding `://` indicate a schemeless `://` rather than a chained URL.
     */
    private static function endsWithRfc3986Scheme(string $segment): bool
    {
        $len = strlen($segment);
        $start = $len;
        while ($start > 0 && self::isAsciiSchemeChar($segment[$start - 1])) {
            $start--;
        }

        if ($start >= $len) {
            return false;
        }

        $firstOrd = ord($segment[$start]);

        return ($firstOrd >= 0x41 && $firstOrd <= 0x5A)
            || ($firstOrd >= 0x61 && $firstOrd <= 0x7A);
    }

    /**
     * Returns `true` when a post-whitespace `@` on the same line after a pathless URL token looks
     * like malformed whitespace-split userinfo rather than an unrelated prose email (such as
     * `"error connecting to https://api.service.internal (contact ops@example.com for help)"`).
     */
    private static function looksLikeTrailingUserinfo(string $token, string $beforeFirstAt): bool
    {
        // WHATWG URL parsing strips ASCII tabs/CR/LF inside authorities; a tab-split continuation
        // without any ASCII space before `@` is always authority userinfo, never prose.
        if (! str_contains($beforeFirstAt, ' ')) {
            return true;
        }

        // Only treat `(`, `)`, `,`, `;` as a prose boundary when separated by whitespace
        // (e.g. `https://api.internal (contact ops@example.com)` or `..., ops@example.com`),
        // NOT when embedded inside a credential token (e.g. `https://alice:pass (1)@example.com`
        // or `https://alice:8080 foo,bar@example.com`).
        if (preg_match('/(?:^|\s)[(),;]|[(),;]\s/', $beforeFirstAt) === 1
            && ! str_contains($token, ':')
            || preg_match('/\s\([^()]*\s/', $beforeFirstAt) === 1
            || preg_match('/[(),;]\s/', $beforeFirstAt) === 1) {
            return false;
        }

        if (str_contains($token, ':')) {
            return true;
        }

        if ($token !== '' && str_contains(',;)', $token[strlen($token) - 1])) {
            return false;
        }

        $trimmed = ltrim($beforeFirstAt, self::CONTROL_OR_WHITESPACE);

        return strcspn($trimmed, self::CONTROL_OR_WHITESPACE) === strlen($trimmed);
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
            $hasDelim = strcspn($between, '/?#'.self::CONTROL_OR_WHITESPACE) < strlen($between);
            if ($hasDelim && self::endsWithRfc3986Scheme($between)) {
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
