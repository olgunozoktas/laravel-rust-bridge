<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Contracts;

use Olgun\RustBridge\Exceptions\SidecarTransportException;

interface SidecarTransportInterface
{
    /**
     * Dispatches one RPC call to a registered Rust sidecar module and returns its decoded `result`.
     *
     * Automatic reconnect-and-retry after a dropped reused socket is disabled by default so
     * non-idempotent operations can never execute twice. Pass `$idempotent = true` only for
     * safe, repeatable operations (such as health checks or read-only queries).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws SidecarTransportException
     */
    public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array;

    /**
     * Closes any open persistent connection to the sidecar.
     */
    public function disconnect(): void;
}
