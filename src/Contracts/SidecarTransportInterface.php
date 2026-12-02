<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Contracts;

use Olgun\RustBridge\Exceptions\SidecarTransportException;

interface SidecarTransportInterface
{
    /**
     * Dispatches one RPC call to a registered Rust sidecar module and returns its decoded `result`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws SidecarTransportException
     */
    public function call(string $module, string $action, array $payload = []): array;

    /**
     * Closes any open persistent connection to the sidecar.
     */
    public function disconnect(): void;
}
