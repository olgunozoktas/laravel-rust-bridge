<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Exceptions;

final class SidecarTransportException extends RustBridgeException
{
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
            ],
        );
    }
}
