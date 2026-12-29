<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use InvalidArgumentException;

/**
 * One RPC call in a pipelined batch (`SidecarPipelineInterface::callMany()`): the module, the action and the payload.
 */
final readonly class SidecarCall
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $module,
        public string $action,
        #[\SensitiveParameter]
        public array $payload = [],
    ) {
        if ($this->module === '' || $this->action === '') {
            throw new InvalidArgumentException('A sidecar call needs a module and an action.');
        }
    }

    /**
     * Prevents sensitive RPC payload data from leaking into dumps, logs, or error trackers.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'module' => $this->module,
            'action' => $this->action,
            'payload' => '[REDACTED]',
        ];
    }
}
