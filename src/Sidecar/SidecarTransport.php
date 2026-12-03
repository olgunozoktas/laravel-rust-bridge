<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

use JsonException;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

final class SidecarTransport implements SidecarTransportInterface
{
    /** Default cap on one response line (16 MiB), so a faulty or hostile peer cannot exhaust PHP memory. */
    public const DEFAULT_MAX_RESPONSE_BYTES = 16 * 1024 * 1024;

    /** Bytes read per `fgets()` call while a response line is collected. */
    private const READ_CHUNK_BYTES = 65_536;

    /** Server error codes that the sidecar sends with an empty `id`, because it could not read the request. */
    private const REQUEST_REJECTION_CODES = ['MALFORMED_JSON', 'FRAME_TOO_LARGE'];

    /** @var resource|null */
    private $stream = null;

    private int $sequence = 0;

    public function __construct(
        private readonly string $endpoint,
        private readonly float $connectTimeoutSeconds = 2.0,
        private readonly float $readTimeoutSeconds = 30.0,
        private readonly bool $persistent = true,
        #[\SensitiveParameter]
        private readonly ?string $authToken = null,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
    ) {}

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
            $frame = json_encode($envelope, JSON_THROW_ON_ERROR)."\n";
        } catch (JsonException $exception) {
            // A payload that PHP cannot encode is the caller's fault, not a sidecar failure.
            throw SidecarTransportException::invalidRequest(
                $this->endpoint,
                'Failed to encode request JSON: '.$exception->getMessage(),
            );
        }

        $reusedConnection = $this->stream !== null;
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

        // The sidecar could not read this request (it sends an empty id) and closes the connection: the request was
        // bad, the sidecar is healthy.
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
    }

    private function exchange(string $frame, string $module, string $action): ?string
    {
        $stream = $this->connect();

        $totalLength = strlen($frame);
        $written = @fwrite($stream, $frame);
        if ($written === false || $written === 0) {
            $this->disconnect();

            return null;
        }

        // Only allocate slices via substr() on the rare partial-write slow path.
        $writtenTotal = $written;
        while ($writtenTotal < $totalLength) {
            $chunkWritten = @fwrite($stream, substr($frame, $writtenTotal));
            if ($chunkWritten === false || $chunkWritten === 0) {
                $this->disconnect();

                return null;
            }
            $writtenTotal += $chunkWritten;
        }

        @fflush($stream);

        // Collect one line in bounded chunks: a line counts only when it ends in "\n", and it may not grow past
        // $maxResponseBytes.
        $line = '';
        while (true) {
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

            $line .= $chunk;
            if (str_ends_with($chunk, "\n")) {
                return $line;
            }

            if (strlen($line) > max(1, $this->maxResponseBytes)) {
                throw $this->protocolFailure(sprintf(
                    'Response line exceeds the %d byte limit (rust_bridge.sidecar.max_response_bytes).',
                    $this->maxResponseBytes,
                ));
            }
        }
    }

    /**
     * @return resource
     */
    private function connect()
    {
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

        $seconds = (int) floor($this->readTimeoutSeconds);
        $microseconds = (int) round(($this->readTimeoutSeconds - $seconds) * 1_000_000);
        stream_set_timeout($stream, max(0, $seconds), max(0, $microseconds));

        $this->stream = $stream;

        return $stream;
    }
}
