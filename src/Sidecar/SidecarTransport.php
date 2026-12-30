<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

use Closure;
use InvalidArgumentException;
use JsonException;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarReply;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

final class SidecarTransport implements SidecarPipelineInterface
{
    /** Default cap on one response line (16 MiB), so a faulty or hostile peer cannot exhaust PHP memory. */
    public const DEFAULT_MAX_RESPONSE_BYTES = 16 * 1024 * 1024;

    /** Minimum allowed cap on one response line (512 bytes, matching Rust MIN_MAX_RESPONSE_BYTES). */
    public const MIN_MAX_RESPONSE_BYTES = 512;

    /** Hard upper ceiling on one response line (256 MiB), preventing int->float overflow on `$limit + 1` and OOM. */
    public const MAX_ALLOWED_RESPONSE_BYTES = 256 * 1024 * 1024;

    /** Maximum outgoing NDJSON request frame size (4 MiB, matching the Rust sidecar MAX_LINE_BYTES). */
    public const MAX_REQUEST_FRAME_BYTES = 4 * 1024 * 1024;

    /** Default maximum number of calls allowed in a single pipelined callMany() batch. */
    public const DEFAULT_MAX_BATCH_CALLS = 256;

    /** Hard upper ceiling on calls in a single pipelined callMany() batch. */
    public const MAX_ALLOWED_BATCH_CALLS = 10_000;

    /** Default aggregate response byte cap across a single pipelined callMany() batch (64 MiB). */
    public const DEFAULT_MAX_BATCH_RESPONSE_BYTES = PipelinedExchange::DEFAULT_MAX_BATCH_RESPONSE_BYTES;

    /** Hard upper ceiling on aggregate response bytes across a single pipelined callMany() batch (512 MiB). */
    public const MAX_ALLOWED_BATCH_RESPONSE_BYTES = PipelinedExchange::MAX_ALLOWED_BATCH_RESPONSE_BYTES;

    /** Bytes read per `fgets()` call while a response line is collected. */
    private const READ_CHUNK_BYTES = 65_536;

    /** Maximum slice written per `fwrite()` call on the partial-write path (64 KiB, avoiding O(N^2) copies). */
    private const WRITE_CHUNK_BYTES = 65_536;

    /** Consecutive UNAUTHORIZED replies after which the sidecar closes the connection by design. */
    private const MAX_CONSECUTIVE_UNAUTHORIZED = 3;

    /** Server error codes that the sidecar may send with an empty `id` before closing the connection. */
    private const REQUEST_REJECTION_CODES = ['MALFORMED_JSON', 'FRAME_TOO_LARGE', 'INVALID_REQUEST_ID', 'RESPONSE_TOO_LARGE'];

    /** Reusable error-handler closure shared across exchanges (zero per-RPC allocations, zero GC cycles). */
    private static ?Closure $ioErrorHandler = null;

    /** Latest stream warning captured inside the active exchange(). */
    private static ?string $lastIoWarning = null;

    /** @var resource|null */
    private $stream = null;

    /** OS PID that opened `$this->stream`, preventing inherited persistent sockets across POSIX `fork()`. */
    private ?int $streamOwnerPid = null;

    /** Per-connection count of consecutive UNAUTHORIZED replies (mirrors Rust server connection state). */
    private int $consecutiveUnauthorized = 0;

    /** True only when a prior multi-chunk or slow-write exchange shortened the socket's read/write timeout. */
    private bool $timeoutDirty = false;

    private int $sequence = 0;

    private readonly ?string $authToken;

    public function __construct(
        private readonly string $endpoint,
        private readonly float $connectTimeoutSeconds = 2.0,
        private readonly float $readTimeoutSeconds = 30.0,
        private readonly bool $persistent = true,
        #[\SensitiveParameter]
        ?string $authToken = null,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private readonly int $maxBatchCalls = self::DEFAULT_MAX_BATCH_CALLS,
        private readonly int $maxBatchResponseBytes = self::DEFAULT_MAX_BATCH_RESPONSE_BYTES,
    ) {
        $trimmedToken = $authToken !== null ? trim($authToken) : null;
        $this->authToken = ($trimmedToken !== null && $trimmedToken !== '') ? $trimmedToken : null;

        PipelinedExchange::validateTimeoutSeconds($this->connectTimeoutSeconds, 'SidecarTransport connectTimeoutSeconds');
        PipelinedExchange::validateTimeoutSeconds($this->readTimeoutSeconds, 'SidecarTransport readTimeoutSeconds');

        if ($this->maxResponseBytes < self::MIN_MAX_RESPONSE_BYTES || $this->maxResponseBytes > self::MAX_ALLOWED_RESPONSE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'SidecarTransport maxResponseBytes must be between %d and %d.',
                self::MIN_MAX_RESPONSE_BYTES,
                self::MAX_ALLOWED_RESPONSE_BYTES,
            ));
        }

        if ($this->maxBatchCalls < 1 || $this->maxBatchCalls > self::MAX_ALLOWED_BATCH_CALLS) {
            throw new InvalidArgumentException(sprintf(
                'SidecarTransport maxBatchCalls must be between 1 and %d.',
                self::MAX_ALLOWED_BATCH_CALLS,
            ));
        }

        if ($this->maxBatchResponseBytes < self::MIN_MAX_RESPONSE_BYTES || $this->maxBatchResponseBytes > self::MAX_ALLOWED_BATCH_RESPONSE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'SidecarTransport maxBatchResponseBytes must be between %d and %d.',
                self::MIN_MAX_RESPONSE_BYTES,
                self::MAX_ALLOWED_BATCH_RESPONSE_BYTES,
            ));
        }
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    /**
     * Prevents the shared sidecar auth token from leaking into dumps, logs, or error trackers.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'readTimeoutSeconds' => $this->readTimeoutSeconds,
            'persistent' => $this->persistent,
            'authToken' => $this->authToken !== null ? '[REDACTED]' : null,
            'connected' => is_resource($this->stream),
            'sequence' => $this->sequence,
            'maxResponseBytes' => $this->maxResponseBytes,
            'maxBatchCalls' => $this->maxBatchCalls,
            'maxBatchResponseBytes' => $this->maxBatchResponseBytes,
        ];
    }

    /**
     * Sends one NDJSON RPC frame to the long-lived Rust sidecar and returns its decoded `result` payload.
     *
     * Automatic retry on a dropped reused socket happens only when `$idempotent` is `true`,
     * preventing duplicate side effects on write operations whose first attempt already executed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws SidecarTransportException
     */
    public function call(
        string $module,
        string $action,
        #[\SensitiveParameter]
        array $payload = [],
        bool $idempotent = false,
    ): array {
        // Sequential per-connection ID avoids a CSPRNG syscall on every hot RPC call.
        $requestId = 'r'.(++$this->sequence);
        $frame = $this->encodeFrame($requestId, $module, $action, $payload);

        $reusedConnection = false;
        $rawLine = $this->exchange($frame, $module, $action, $reusedConnection);

        // Only retry a dropped reused persistent socket when the caller marks the call idempotent.
        // Retrying a write after a mid-flight disconnect can execute the mutation twice; a fresh socket
        // (including one reopened after feof() or fork()) is never retried.
        if ($rawLine === null && $reusedConnection && $idempotent) {
            $this->disconnect();
            $retryReused = false;
            $rawLine = $this->exchange($frame, $module, $action, $retryReused);
        }

        if ($rawLine === null) {
            $this->disconnect();
            throw SidecarTransportException::protocolError(
                $this->endpoint,
                'Sidecar closed the connection before sending a response.',
            );
        }

        if (! $this->persistent) {
            $this->disconnect();
        }

        return $this->decodeReply($rawLine, $requestId, $module, $action);
    }

    /**
     * Writes every call on one connection, then reads the replies in the same order (see SidecarPipelineInterface).
     *
     * @param  list<SidecarCall>  $calls
     * @return list<SidecarReply>
     *
     * @throws SidecarTransportException
     */
    public function callMany(
        #[\SensitiveParameter]
        array $calls,
        bool $idempotent = false,
    ): array {
        $calls = array_values($calls);
        if ($calls === []) {
            return [];
        }

        $maxBatch = max(1, $this->maxBatchCalls);
        if (count($calls) > $maxBatch) {
            throw SidecarTransportException::invalidRequest(
                $this->endpoint,
                sprintf(
                    'Pipelined batch of %d calls exceeds maximum allowed %d calls (rust_bridge.sidecar.max_batch_calls).',
                    count($calls),
                    $maxBatch,
                ),
            );
        }

        // Encode every frame first: a payload that cannot be encoded stops the batch before any frame is sent.
        $requestIds = [];
        $frames = [];
        foreach ($calls as $index => $call) {
            if (! $call instanceof SidecarCall) {
                throw new InvalidArgumentException(sprintf('callMany() item %d is not a %s.', $index, SidecarCall::class));
            }

            $requestIds[] = $requestId = 'r'.(++$this->sequence);
            $frames[] = $this->encodeFrame($requestId, $call->module, $call->action, $call->payload);
        }

        $reusedConnection = false;
        $stream = $this->connect($reusedConnection);
        $exchange = PipelinedExchange::run(
            $stream,
            $frames,
            $this->maxResponseBytes,
            $this->readTimeoutSeconds,
            $this->maxBatchResponseBytes,
        );

        // Same rule as call(): repeat the batch only for idempotent calls, and only when a live reused socket
        // was closed before any reply came back (never retry a fresh socket opened after feof() or fork()).
        if ($exchange['lines'] === [] && $exchange['stop'] === 'closed' && $reusedConnection && $idempotent) {
            $this->disconnect();
            $retryReused = false;
            $exchange = PipelinedExchange::run(
                $this->connect($retryReused),
                $frames,
                $this->maxResponseBytes,
                $this->readTimeoutSeconds,
                $this->maxBatchResponseBytes,
            );
        }

        $replies = [];
        $unanswered = null;

        foreach ($calls as $index => $call) {
            if ($unanswered !== null) {
                $replies[] = SidecarReply::failure($unanswered);

                continue;
            }

            $line = $exchange['lines'][$index] ?? null;
            if ($line === null) {
                $replies[] = SidecarReply::failure(PipelinedExchange::stopFailure(
                    $exchange['stop'],
                    $this->endpoint,
                    $this->readTimeoutSeconds,
                    $this->maxResponseBytes,
                    $call,
                    $this->maxBatchResponseBytes,
                ));
                $unanswered = PipelinedExchange::unansweredFailure($this->endpoint);

                continue;
            }

            try {
                $replies[] = SidecarReply::success($this->decodeReply($line, $requestIds[$index], $call->module, $call->action));
            } catch (SidecarTransportException $exception) {
                $replies[] = SidecarReply::failure($exception);

                if (! $exception->isTransportFailure()) {
                    // decodeReply() disconnected the socket on a caller-induced request rejection (MALFORMED_JSON,
                    // FRAME_TOO_LARGE, INVALID_REQUEST_ID) OR on reaching MAX_CONSECUTIVE_UNAUTHORIZED across
                    // this connection: downstream batch items are aborted without tripping the circuit breaker.
                    if (! is_resource($this->stream)) {
                        $reason = ($exception->context()['error_code'] ?? null) === 'UNAUTHORIZED'
                            ? 'No reply: an earlier call of this pipelined batch triggered consecutive UNAUTHORIZED rejections and closed the connection.'
                            : 'No reply: an earlier call of this pipelined batch was rejected by the sidecar and closed the connection.';
                        $unanswered = PipelinedExchange::abortedInBatchFailure($this->endpoint, $reason);
                    }
                } elseif (! is_resource($this->stream)) {
                    // decodeReply() closed the socket on a genuine protocol error: later lines are untrustworthy.
                    $unanswered = PipelinedExchange::unansweredFailure($this->endpoint);
                }
            }
        }

        if (! $exchange['clean'] || ! $this->persistent) {
            $this->disconnect();
        }

        return $replies;
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws SidecarTransportException
     */
    private function encodeFrame(
        string $requestId,
        string $module,
        string $action,
        #[\SensitiveParameter]
        array $payload,
    ): string {
        $envelope = [
            'id' => $requestId,
            'module' => $module,
            'action' => $action,
            'payload' => $payload === [] ? (object) [] : $payload,
        ];

        if ($this->authToken !== null) {
            $envelope['auth_token'] = $this->authToken;
        }

        try {
            $frame = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        } catch (JsonException $exception) {
            // A payload that PHP cannot encode is the caller's fault, not a sidecar failure.
            throw SidecarTransportException::invalidRequest(
                $this->endpoint,
                'Failed to encode request JSON: '.$exception->getMessage(),
            );
        }

        if (strlen($frame) > self::MAX_REQUEST_FRAME_BYTES) {
            throw SidecarTransportException::invalidRequest(
                $this->endpoint,
                sprintf(
                    'Encoded request frame (%d bytes) exceeds maximum allowed %d bytes.',
                    strlen($frame),
                    self::MAX_REQUEST_FRAME_BYTES,
                ),
            );
        }

        return $frame;
    }

    /**
     * Decodes one reply line and checks it against its request: the id, `ok`, and the `result` object.
     *
     * @return array<string, mixed>
     *
     * @throws SidecarTransportException
     */
    private function decodeReply(
        #[\SensitiveParameter]
        string $rawLine,
        string $requestId,
        string $module,
        string $action,
    ): array {
        try {
            $decoded = json_decode($rawLine, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw $this->protocolFailure('Malformed JSON response from sidecar: '.$exception->getMessage());
        }

        if (! is_array($decoded)) {
            throw $this->protocolFailure('Expected a JSON object response from sidecar.');
        }

        $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $errorCode = (string) ($error['code'] ?? 'UNKNOWN_ERROR');

        // The sidecar could not read or accept this request (it sends an empty id) and closes the connection:
        // the request was bad, the sidecar is healthy.
        if (($decoded['id'] ?? null) === '' && ($decoded['ok'] ?? null) === false
            && in_array($errorCode, self::REQUEST_REJECTION_CODES, true)) {
            $this->disconnect();

            throw SidecarTransportException::rpcError(
                module: $module,
                action: $action,
                errorCode: $errorCode,
                message: (string) ($error['message'] ?? 'Sidecar could not read the request'),
            );
        }

        if (($decoded['id'] ?? null) !== $requestId) {
            throw $this->protocolFailure(
                sprintf('Mismatched response ID (expected %s, got %s).', $requestId, (string) ($decoded['id'] ?? 'null')),
            );
        }

        if (($decoded['ok'] ?? false) !== true) {
            if ($errorCode === 'UNAUTHORIZED') {
                $this->consecutiveUnauthorized++;
                if ($this->consecutiveUnauthorized >= self::MAX_CONSECUTIVE_UNAUTHORIZED) {
                    // The Rust sidecar closes the connection immediately after the 3rd consecutive UNAUTHORIZED;
                    // drop our cached stream now so subsequent calls never reuse a server-closed socket.
                    $this->disconnect();
                }
            } else {
                $this->consecutiveUnauthorized = 0;
            }

            throw SidecarTransportException::rpcError(
                module: $module,
                action: $action,
                errorCode: $errorCode,
                message: (string) ($error['message'] ?? 'Unknown sidecar error'),
            );
        }

        $result = $decoded['result'] ?? null;
        if (! is_array($result)) {
            throw $this->protocolFailure('Missing or invalid `result` object in sidecar response.');
        }

        $this->consecutiveUnauthorized = 0;

        return $result;
    }

    /**
     * Closes the socket before a protocol error is thrown: after a bad or unexpected line, the next line on this
     * connection could be the answer to an earlier request.
     */
    private function protocolFailure(string $reason): SidecarTransportException
    {
        $this->disconnect();

        return SidecarTransportException::protocolError($this->endpoint, $reason);
    }

    public function disconnect(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }

        $this->stream = null;
        $this->streamOwnerPid = null;
        $this->consecutiveUnauthorized = 0;
        $this->timeoutDirty = false;
    }

    /**
     * Clamps max response line bytes to `[1, MAX_ALLOWED_RESPONSE_BYTES]` (`256 MiB`, formally verified by AnTT)
     * so `$limit + 1` can never overflow 64-bit PHP `int` into `float`.
     *
     * @antt requires: maxBytes >= 0
     * @antt ensures: result >= 1 && result <= 268435456
     */
    public static function effectiveMaxResponseBytes(int $maxBytes): int
    {
        if ($maxBytes < 1) {
            return 1;
        }

        return $maxBytes > 268_435_456 ? 268_435_456 : $maxBytes;
    }

    /**
     * Bounds a single write slice to at most `$maxChunk` bytes (formally verified by AnTT).
     *
     * @antt requires: remaining >= 1 && maxChunk >= 1
     * @antt ensures: result >= 1 && result <= remaining && result <= maxChunk
     */
    public static function effectiveWriteChunkSize(int $remaining, int $maxChunk): int
    {
        return $remaining > $maxChunk ? $maxChunk : $remaining;
    }

    /**
     * Bounds a single response read chunk to at most `$remaining` and `$maxChunk` bytes
     * so `fgets()` never reads past `$maxResponseBytes + 1` bytes before newline (formally verified by AnTT).
     *
     * @antt requires: remaining >= 1 && maxChunk >= 1
     * @antt ensures: result >= 1 && result <= remaining && result <= maxChunk
     */
    public static function effectiveReadChunkSize(int $remaining, int $maxChunk): int
    {
        return $remaining > $maxChunk ? $maxChunk : $remaining;
    }

    private function exchange(
        #[\SensitiveParameter]
        string $frame,
        string $module,
        string $action,
        ?bool &$reused = null,
    ): ?string {
        $stream = $this->connect($reused);
        // Only restore full read timeout if a previous call shortened it (0 setsockopt syscalls on common fast path).
        if ($this->timeoutDirty) {
            $this->applyFullReadTimeout($stream);
            $this->timeoutDirty = false;
        }

        $limit = self::effectiveMaxResponseBytes(max(0, $this->maxResponseBytes));
        $totalBudgetNs = PipelinedExchange::computeTimeoutBudgetNs($this->readTimeoutSeconds);
        $startNs = hrtime(true);
        $deadlineNs = $startNs + $totalBudgetNs;

        $totalLength = strlen($frame);
        $writtenTotal = 0;
        $line = '';
        $chunks = 0;

        self::$ioErrorHandler ??= static function (int $severity, string $message): bool {
            self::$lastIoWarning = $message;

            return true;
        };
        $previousIoWarning = self::$lastIoWarning;
        self::$lastIoWarning = null;
        set_error_handler(self::$ioErrorHandler);

        try {
            // Bounded 64 KiB monotonic write loop: eliminates O(N^2) substr() copies and respects $deadlineNs.
            while ($writtenTotal < $totalLength) {
                if ($writtenTotal > 0) {
                    $this->timeoutDirty = true;
                    $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);
                }

                $remainingBytes = $totalLength - $writtenTotal;
                $sliceLen = self::effectiveWriteChunkSize($remainingBytes, self::WRITE_CHUNK_BYTES);
                $slice = ($writtenTotal === 0 && $totalLength <= self::WRITE_CHUNK_BYTES)
                    ? $frame
                    : substr($frame, $writtenTotal, $sliceLen);

                $chunkWritten = $this->writeSliceWithEintrRetry($stream, $slice, $deadlineNs, $module, $action);
                if ($chunkWritten === false || $chunkWritten === 0) {
                    $meta = stream_get_meta_data($stream);
                    $this->disconnect();

                    if (($meta['timed_out'] ?? false) === true) {
                        throw SidecarTransportException::timeout(
                            $this->endpoint,
                            $this->readTimeoutSeconds,
                            $module,
                            $action,
                        );
                    }

                    return null;
                }

                $writtenTotal += $chunkWritten;
            }

            // Tighten socket timeout before the first bounded read ONLY if the write phase consumed meaningful time
            // (>= 1 ms or >= 5% of budget) or required multiple chunks; fast single-chunk writes keep the
            // already-configured full socket timeout (dropping common-path setsockopt syscalls from 6 -> 0).
            $writeElapsedNs = hrtime(true) - $startNs;
            $tightenThresholdNs = min(1_000_000, intdiv($totalBudgetNs, 20));
            if ($this->timeoutDirty || $writeElapsedNs >= $tightenThresholdNs) {
                $this->timeoutDirty = true;
                $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);
            }

            while (true) {
                if ($chunks > 0) {
                    $this->timeoutDirty = true;
                    $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);
                }

                // Strictly bound each fgets() read to at most min(READ_CHUNK_BYTES, ($limit + 1) - strlen($line))
                // bytes so a peer omitting `\n` cannot read past `$limit + 1` bytes into PHP memory or stall.
                $remainingAllowed = ($limit + 1) - strlen($line);
                if ($remainingAllowed < 1) {
                    throw $this->protocolFailure(sprintf(
                        'Response line exceeds the %d byte limit (rust_bridge.sidecar.max_response_bytes).',
                        $this->maxResponseBytes,
                    ));
                }
                $readBytes = self::effectiveReadChunkSize($remainingAllowed, self::READ_CHUNK_BYTES);
                $chunk = $this->readChunkWithEintrRetry($stream, $readBytes + 1, $deadlineNs, $module, $action);
                if ($chunk === false) {
                    $meta = stream_get_meta_data($stream);
                    $this->disconnect();

                    if (($meta['timed_out'] ?? false) === true) {
                        throw SidecarTransportException::timeout(
                            $this->endpoint,
                            $this->readTimeoutSeconds,
                            $module,
                            $action,
                        );
                    }

                    if ($line !== '') {
                        // The sidecar received the request and then stopped mid-answer: no retry.
                        throw $this->protocolFailure('Sidecar closed the connection in the middle of a response line.');
                    }

                    return null;
                }

                if ($chunks === 0 && str_ends_with($chunk, "\n")) {
                    if (strlen($chunk) > $limit) {
                        throw $this->protocolFailure(sprintf(
                            'Response line exceeds the %d byte limit (rust_bridge.sidecar.max_response_bytes).',
                            $this->maxResponseBytes,
                        ));
                    }

                    return $chunk;
                }

                $chunks++;
                $line .= $chunk;
                if (strlen($line) > $limit) {
                    throw $this->protocolFailure(sprintf(
                        'Response line exceeds the %d byte limit (rust_bridge.sidecar.max_response_bytes).',
                        $this->maxResponseBytes,
                    ));
                }

                if (str_ends_with($chunk, "\n")) {
                    return $line;
                }
            }
        } finally {
            restore_error_handler();
            self::$lastIoWarning = $previousIoWarning;
            if ($this->timeoutDirty && is_resource($this->stream) && $this->stream === $stream) {
                $this->applyFullReadTimeout($stream);
                $this->timeoutDirty = false;
            }
        }
    }

    /**
     * Writes one frame slice with scoped `EINTR` handling bounded by `$deadlineNs`, without clobbering
     * `error_get_last()` or leaking `$slice` (containing `auth_token`) into exception stack traces.
     *
     * @param  resource  $stream
     *
     * @throws SidecarTransportException
     */
    private function writeSliceWithEintrRetry(
        $stream,
        #[\SensitiveParameter]
        string $slice,
        int $deadlineNs,
        string $module,
        string $action,
    ): int|false {
        while (true) {
            self::$lastIoWarning = null;
            $written = fwrite($stream, $slice);

            if ($written !== false && $written > 0) {
                return $written;
            }

            if (PipelinedExchange::isInterruptedSystemCall(self::$lastIoWarning)) {
                $this->timeoutDirty = true;
                $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);

                continue;
            }

            return $written;
        }
    }

    /**
     * Reads one bounded chunk (`<= $maxLength - 1` bytes) with scoped `EINTR` handling bounded by `$deadlineNs`
     * without clobbering `error_get_last()`.
     *
     * @param  resource  $stream
     *
     * @throws SidecarTransportException
     */
    private function readChunkWithEintrRetry(
        $stream,
        int $maxLength,
        int $deadlineNs,
        string $module,
        string $action,
    ): string|false {
        while (true) {
            self::$lastIoWarning = null;
            $chunk = fgets($stream, $maxLength);

            if ($chunk !== false && $chunk !== '') {
                return $chunk;
            }

            if (PipelinedExchange::isInterruptedSystemCall(self::$lastIoWarning)) {
                $this->timeoutDirty = true;
                $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);

                continue;
            }

            return false;
        }
    }

    /**
     * Tightens `$stream`'s timeout to the remaining monotonic deadline, throwing a timeout exception if expired.
     *
     * @param  resource  $stream
     *
     * @throws SidecarTransportException
     */
    private function applyRemainingDeadlineTimeout($stream, int $deadlineNs, string $module, string $action): void
    {
        $remainingNs = $deadlineNs - hrtime(true);
        if ($remainingNs <= 0) {
            $this->disconnect();
            throw SidecarTransportException::timeout(
                $this->endpoint,
                $this->readTimeoutSeconds,
                $module,
                $action,
            );
        }

        $this->timeoutDirty = true;
        $sec = intdiv($remainingNs, 1_000_000_000);
        $usec = intdiv($remainingNs % 1_000_000_000, 1_000);
        stream_set_timeout($stream, $sec, $sec === 0 ? PipelinedExchange::clampMicros($usec) : $usec);
    }

    /**
     * @param  resource  $stream
     */
    private function applyFullReadTimeout($stream): void
    {
        $timeout = max(0.001, $this->readTimeoutSeconds);
        $seconds = (int) floor($timeout);
        $microseconds = (int) round(($timeout - $seconds) * 1_000_000);
        if ($microseconds >= 1_000_000) {
            $seconds++;
            $microseconds = 0;
        }

        stream_set_timeout(
            $stream,
            max(0, $seconds),
            $seconds === 0 ? PipelinedExchange::clampMicros(max(0, $microseconds)) : max(0, $microseconds),
        );
    }

    /**
     * Probes an idle persistent stream for half-closed peer FIN/RST or unexpected trailing bytes before reuse
     * using non-blocking `stream_socket_recvfrom(..., STREAM_PEEK)` (avoiding `stream_select()`'s
     * `FD_SETSIZE = 1024` descriptor limit and per-probe error handler churn).
     *
     * On a healthy idle socket, non-blocking `STREAM_PEEK` returns `false` (`EAGAIN`) while `feof()` stays `false`.
     * A peer FIN returns `''`, unexpected trailing bytes return a non-empty string, and a peer RST sets `feof()`
     * to `true` — all causing a clean reconnect.
     *
     * @param  resource  $stream
     */
    private function isStreamReusable($stream): bool
    {
        if (! is_resource($stream) || feof($stream)) {
            return false;
        }

        $meta = stream_get_meta_data($stream);
        if (($meta['unread_bytes'] ?? 0) > 0) {
            return false;
        }

        if (! stream_set_blocking($stream, false)) {
            return false;
        }

        $reusable = false;
        try {
            $peek = @stream_socket_recvfrom($stream, 1, STREAM_PEEK);
            $reusable = $peek === false && ! feof($stream);
        } finally {
            if (! is_resource($stream) || ! stream_set_blocking($stream, true)) {
                $reusable = false;
            }
        }

        return $reusable;
    }

    /**
     * Connects or reuses an active persistent stream, setting `$reused = true` ONLY when an existing live
     * stream from the current PID passed the half-closed/trailing-bytes probe (never after `feof()`, FIN/RST,
     * trailing bytes, or a post-fork reconnect).
     *
     * @return resource
     */
    private function connect(?bool &$reused = null)
    {
        $reused = false;
        $currentPid = getmypid();
        $ownerPid = $currentPid !== false ? $currentPid : null;

        // POSIX fork() guard: drop any persistent socket inherited from a parent worker process.
        if ($this->stream !== null && $this->streamOwnerPid !== $ownerPid) {
            $this->disconnect();
        }

        if (is_resource($this->stream) && $this->isStreamReusable($this->stream)) {
            $reused = true;

            return $this->stream;
        }

        $this->disconnect();

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            $this->endpoint,
            $errno,
            $errstr,
            $this->connectTimeoutSeconds,
            STREAM_CLIENT_CONNECT,
        );

        if (! is_resource($stream)) {
            throw SidecarTransportException::connectionFailed(
                $this->endpoint,
                sprintf('[%d] %s', $errno, $errstr !== '' ? $errstr : 'connection refused'),
            );
        }

        stream_set_blocking($stream, true);
        $streamBufSize = min(self::READ_CHUNK_BYTES, $this->maxResponseBytes + 1);
        @stream_set_chunk_size($stream, $streamBufSize);
        @stream_set_read_buffer($stream, $streamBufSize);
        @stream_set_write_buffer($stream, 0);
        $this->applyFullReadTimeout($stream);
        $this->timeoutDirty = false;

        $this->stream = $stream;
        $this->streamOwnerPid = $ownerPid;

        return $stream;
    }
}
