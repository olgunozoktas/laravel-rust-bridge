<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Exceptions;

final class SidecarTransportException extends RustBridgeException
{
    public function isTransportFailure(): bool
    {
        return (bool) ($this->context()['transport_failure'] ?? false);
    }

    /**
     * Returns true when the request failed local pre-send validation (e.g. non-UTF-8 JSON or > 4 MiB frame)
     * before the sidecar socket was contacted.
     */
    public function isLocalRequestError(): bool
    {
        return (bool) ($this->context()['local_request_error'] ?? false);
    }

    /**
     * Returns true when this batch call was aborted after an earlier caller-induced rejection
     * closed the connection (not a transport failure and does not trip the circuit breaker).
     */
    public function isAbortedInBatch(): bool
    {
        return (bool) ($this->context()['aborted_in_batch'] ?? false);
    }

    /**
     * Returns true when this exception came from a live remote RPC reply (not a transport failure, not a
     * local pre-send validation error, and not a downstream batch abort), proving the sidecar is reachable.
     */
    public function provesSidecarReachable(): bool
    {
        return ! $this->isTransportFailure() && ! $this->isLocalRequestError() && ! $this->isAbortedInBatch();
    }

    public static function connectionFailed(string $endpoint, string $reason): self
    {
        return new self(
            sprintf(
                'Could not connect to the Rust sidecar at "%s": %s. '
                .'Start `laravel-rust-bridge-sidecar --listen %s` and verify `rust_bridge.sidecar.endpoint`.',
                $endpoint,
                $reason,
                $endpoint,
            ),
            [
                'endpoint' => $endpoint,
                'reason' => $reason,
                'transport_failure' => true,
            ],
        );
    }

    public static function timeout(string $endpoint, float $timeoutSeconds, string $module, string $action): self
    {
        return new self(
            sprintf(
                'Timed out after %.2fs waiting for sidecar response from "%s" on %s.%s.',
                $timeoutSeconds,
                $endpoint,
                $module,
                $action,
            ),
            [
                'endpoint' => $endpoint,
                'timeout_seconds' => $timeoutSeconds,
                'module' => $module,
                'action' => $action,
                'transport_failure' => true,
            ],
        );
    }

    public static function circuitOpen(string $module, string $action, float $retryAfterSeconds): self
    {
        return new self(
            sprintf(
                'Rust sidecar circuit breaker is open for %s.%s; failing fast for %.2fs before probing recovery.',
                $module,
                $action,
                $retryAfterSeconds,
            ),
            [
                'module' => $module,
                'action' => $action,
                'retry_after_seconds' => round($retryAfterSeconds, 3),
                'transport_failure' => true,
            ],
        );
    }

    public static function protocolError(string $endpoint, string $reason): self
    {
        return new self(
            sprintf('Invalid protocol response from sidecar "%s": %s', $endpoint, $reason),
            [
                'endpoint' => $endpoint,
                'reason' => $reason,
                'transport_failure' => true,
            ],
        );
    }

    /**
     * A request that the transport refused before sending it (for example a payload that cannot be JSON-encoded
     * or an encoded frame exceeding 4 MiB). It is neither a transport failure nor proof of sidecar reachability,
     * so it never opens and never closes the circuit breaker.
     */
    public static function invalidRequest(string $endpoint, string $reason): self
    {
        return new self(
            sprintf('Invalid sidecar request for "%s": %s', $endpoint, $reason),
            [
                'endpoint' => $endpoint,
                'reason' => $reason,
                'transport_failure' => false,
                'local_request_error' => true,
            ],
        );
    }

    /**
     * A downstream call in a pipelined batch aborted because an earlier call triggered a caller-induced
     * sidecar rejection (such as MALFORMED_JSON, FRAME_TOO_LARGE, INVALID_REQUEST_ID, or 3x UNAUTHORIZED)
     * that closed the socket. Never counts as a transport failure and never trips the circuit breaker.
     */
    public static function abortedInBatch(string $endpoint, string $reason): self
    {
        return new self(
            sprintf('Pipelined call aborted on sidecar "%s": %s', $endpoint, $reason),
            [
                'endpoint' => $endpoint,
                'reason' => $reason,
                'transport_failure' => false,
                'aborted_in_batch' => true,
            ],
        );
    }

    public static function rpcError(string $module, string $action, string $errorCode, string $message): self
    {
        return new self(
            sprintf('Rust sidecar rejected %s.%s [%s]: %s', $module, $action, $errorCode, $message),
            [
                'module' => $module,
                'action' => $action,
                'error_code' => $errorCode,
                'transport_failure' => false,
            ],
        );
    }
}
