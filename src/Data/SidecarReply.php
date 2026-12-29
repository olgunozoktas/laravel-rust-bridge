<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use Olgun\RustBridge\Exceptions\SidecarTransportException;

/**
 * The outcome of one call in a pipelined batch: the decoded `result` object, or the error of that call alone.
 *
 * `callMany()` returns one reply for each call, so a failed call does not hide the results of the other calls.
 */
final readonly class SidecarReply
{
    /**
     * @param  array<string, mixed>|null  $value
     */
    private function __construct(
        #[\SensitiveParameter]
        private ?array $value,
        private ?SidecarTransportException $error,
    ) {}

    /**
     * @param  array<string, mixed>  $result
     */
    public static function success(
        #[\SensitiveParameter]
        array $result,
    ): self {
        return new self($result, null);
    }

    public static function failure(SidecarTransportException $error): self
    {
        return new self(null, $error);
    }

    /**
     * Prevents sensitive RPC response payloads from leaking into dumps, logs, or error trackers.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'ok' => $this->error === null,
            'value' => $this->value !== null ? '[REDACTED]' : null,
            'error' => $this->error,
        ];
    }

    public function isOk(): bool
    {
        return $this->error === null;
    }

    public function error(): ?SidecarTransportException
    {
        return $this->error;
    }

    /**
     * Returns the decoded `result` object, or throws the error of this call.
     *
     * @return array<string, mixed>
     *
     * @throws SidecarTransportException
     */
    public function result(): array
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->value ?? [];
    }
}
