<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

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

    /** Maximum outgoing NDJSON request frame size (4 MiB, matching the Rust sidecar MAX_LINE_BYTES). */
    public const MAX_REQUEST_FRAME_BYTES = 4 * 1024 * 1024;

    /** Default maximum number of calls allowed in a single pipelined callMany() batch. */
    public const DEFAULT_MAX_BATCH_CALLS = 256;

    /** Bytes read per `fgets()` call while a response line is collected. */
    private const READ_CHUNK_BYTES = 65_536;

    /** Maximum slice written per `fwrite()` call on the partial-write path (64 KiB, avoiding O(N^2) copies). */
    private const WRITE_CHUNK_BYTES = 65_536;

    /** Consecutive UNAUTHORIZED replies after which the sidecar closes the connection by design. */
    private const MAX_CONSECUTIVE_UNAUTHORIZED = 3;

    /** Server error codes that the sidecar sends with an empty `id`, because it could not read or accept the request. */
    private const REQUEST_REJECTION_CODES = ['MALFORMED_JSON', 'FRAME_TOO_LARGE', 'INVALID_REQUEST_ID'];

    /** @var resource|null */
    private $stream = null;

    /** OS PID that opened `$this->stream`, preventing inherited persistent sockets across POSIX `fork()`. */
    private ?int $streamOwnerPid = null;

    private int $sequence = 0;

    public function __construct(
        private readonly string $endpoint,
        private readonly float $connectTimeoutSeconds = 2.0,
        private readonly float $readTimeoutSeconds = 30.0,
        private readonly bool $persistent = true,
        #[\SensitiveParameter]
        private readonly ?string $authToken = null,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private readonly int $maxBatchCalls = self::DEFAULT_MAX_BATCH_CALLS,
    ) {
        if (! is_finite($this->connectTimeoutSeconds)) {
            throw new InvalidArgumentException('SidecarTransport connectTimeoutSeconds must be a finite float.');
        }

        if (! is_finite($this->readTimeoutSeconds)) {
            throw new InvalidArgumentException('SidecarTransport readTimeoutSeconds must be a finite float.');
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
            'authToken' => $this->authToken !== null && $this->authToken !== '' ? '[REDACTED]' : null,
            'connected' => is_resource($this->stream),
            'sequence' => $this->sequence,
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
    public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
    {
        // Sequential per-connection ID avoids a CSPRNG syscall on every hot RPC call.
        $requestId = 'r'.(++$this->sequence);
        $frame = $this->encodeFrame($requestId, $module, $action, $payload);

        $reusedConnection = $this->stream !== null && $this->streamOwnerPid === getmypid();
        $rawLine = $this->exchange($frame, $module, $action);

        // Only retry a dropped reused persistent socket when the caller marks the call idempotent.
        // Retrying a write after a mid-flight disconnect can execute the mutation twice.
        if ($rawLine === null && $reusedConnection && $idempotent) {
            $this->disconnect();
            $rawLine = $this->exchange($frame, $module, $action);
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
    public function callMany(array $calls, bool $idempotent = false): array
    {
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

        $reusedConnection = $this->stream !== null && $this->streamOwnerPid === getmypid();
        $exchange = PipelinedExchange::run($this->connect(), $frames, $this->maxResponseBytes, $this->readTimeoutSeconds);

        // Same rule as call(): repeat the batch only for idempotent calls, and only when a reused socket was already
        // closed (no reply came back at all).
        if ($exchange['lines'] === [] && $exchange['stop'] === 'closed' && $reusedConnection && $idempotent) {
            $this->disconnect();
            $exchange = PipelinedExchange::run($this->connect(), $frames, $this->maxResponseBytes, $this->readTimeoutSeconds);
        }

        $replies = [];
        $unanswered = null;
        $consecutiveUnauthorized = 0;

        foreach ($calls as $index => $call) {
            if ($unanswered !== null) {
                $replies[] = SidecarReply::failure($unanswered);

                continue;
            }

            $line = $exchange['lines'][$index] ?? null;
            if ($line === null) {
                if ($exchange['stop'] === 'closed' && $consecutiveUnauthorized >= self::MAX_CONSECUTIVE_UNAUTHORIZED) {
                    $aborted = PipelinedExchange::abortedInBatchFailure(
                        $this->endpoint,
                        'No reply: an earlier call of this pipelined batch triggered consecutive UNAUTHORIZED rejections and closed the connection.',
                    );
                    $replies[] = SidecarReply::failure($aborted);
                    $unanswered = $aborted;
                } else {
                    $replies[] = SidecarReply::failure(PipelinedExchange::stopFailure(
                        $exchange['stop'],
                        $this->endpoint,
                        $this->readTimeoutSeconds,
                        $this->maxResponseBytes,
                        $call,
                    ));
                    $unanswered = PipelinedExchange::unansweredFailure($this->endpoint);
                }

                continue;
            }

            try {
                $replies[] = SidecarReply::success($this->decodeReply($line, $requestIds[$index], $call->module, $call->action));
                $consecutiveUnauthorized = 0;
            } catch (SidecarTransportException $exception) {
                $replies[] = SidecarReply::failure($exception);

                if (! $exception->isTransportFailure()) {
                    if (($exception->context()['error_code'] ?? null) === 'UNAUTHORIZED') {
                        $consecutiveUnauthorized++;
                    } else {
                        $consecutiveUnauthorized = 0;
                    }

                    // decodeReply() closed the socket on a caller-induced request rejection (MALFORMED_JSON,
                    // FRAME_TOO_LARGE, INVALID_REQUEST_ID): downstream items are aborted without tripping the circuit.
                    if (! is_resource($this->stream)) {
                        $unanswered = PipelinedExchange::abortedInBatchFailure(
                            $this->endpoint,
                            'No reply: an earlier call of this pipelined batch was rejected by the sidecar and closed the connection.',
                        );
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
    private function encodeFrame(string $requestId, string $module, string $action, array $payload): string
    {
        $envelope = [
            'id' => $requestId,
            'module' => $module,
            'action' => $action,
            'payload' => $payload === [] ? (object) [] : $payload,
        ];

        if ($this->authToken !== null && $this->authToken !== '') {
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
    private function decodeReply(string $rawLine, string $requestId, string $module, string $action): array
    {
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
    }

    /**
     * Floors max response line bytes to at least 1 byte (formally verified by AnTT).
     *
     * @antt requires: maxBytes >= 0
     * @antt ensures: result >= 1 && result >= maxBytes
     */
    public static function effectiveMaxResponseBytes(int $maxBytes): int
    {
        return $maxBytes < 1 ? 1 : $maxBytes;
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

    private function exchange(string $frame, string $module, string $action): ?string
    {
        $stream = $this->connect();
        // Always restore the full configured read timeout before each exchange so a persistent socket
        // never inherits a shortened millisecond timeout left over from a prior multi-chunk call.
        $this->applyFullReadTimeout($stream);

        $limit = self::effectiveMaxResponseBytes(max(0, $this->maxResponseBytes));
        $totalBudgetNs = max(1_000_000, (int) round(max(0.001, $this->readTimeoutSeconds) * 1_000_000_000));
        $deadlineNs = hrtime(true) + $totalBudgetNs;

        $totalLength = strlen($frame);
        $writtenTotal = 0;
        $line = '';
        $chunks = 0;
        $timeoutShortened = false;

        try {
            // Bounded 64 KiB monotonic write loop: eliminates O(N^2) substr() copies and respects $deadlineNs.
            while ($writtenTotal < $totalLength) {
                if ($writtenTotal > 0) {
                    $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);
                    $timeoutShortened = true;
                }

                $remainingBytes = $totalLength - $writtenTotal;
                $sliceLen = self::effectiveWriteChunkSize($remainingBytes, self::WRITE_CHUNK_BYTES);
                $slice = ($writtenTotal === 0 && $totalLength <= self::WRITE_CHUNK_BYTES)
                    ? $frame
                    : substr($frame, $writtenTotal, $sliceLen);

                $chunkWritten = @fwrite($stream, $slice);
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

            @fflush($stream);

            // Tighten socket timeout to remaining monotonic budget before the first fgets() AND every subsequent chunk,
            // so a slow write phase cannot let the read phase exceed $readTimeoutSeconds.
            while (true) {
                $this->applyRemainingDeadlineTimeout($stream, $deadlineNs, $module, $action);
                $timeoutShortened = true;

                $chunk = @fgets($stream, self::READ_CHUNK_BYTES + 1);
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
            if ($timeoutShortened && is_resource($this->stream) && $this->stream === $stream) {
                $this->applyFullReadTimeout($stream);
            }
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
     * @return resource
     */
    private function connect()
    {
        $currentPid = getmypid();
        $ownerPid = $currentPid !== false ? $currentPid : null;

        // POSIX fork() guard: drop any persistent socket inherited from a parent worker process.
        if ($this->stream !== null && $this->streamOwnerPid !== $ownerPid) {
            $this->disconnect();
        }

        if (is_resource($this->stream) && ! feof($this->stream)) {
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
        @stream_set_chunk_size($stream, 65_536);
        @stream_set_read_buffer($stream, 65_536);
        $this->applyFullReadTimeout($stream);

        $this->stream = $stream;
        $this->streamOwnerPid = $ownerPid;

        return $stream;
    }
}
