<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Tests\Support;

use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use RuntimeException;
use Throwable;

/**
 * In-memory SidecarTransportInterface for unit tests: it records each call and answers from a queue.
 * A queued Throwable is thrown; a queued array is returned. An empty queue returns an empty result.
 */
final class RecordingTransport implements SidecarTransportInterface
{
    /** @var list<array{module: string, action: string, payload: array<string, mixed>, idempotent: bool}> */
    public array $calls = [];

    public int $disconnects = 0;

    /** @var list<array<string, mixed>|Throwable> */
    private array $queue;

    /**
     * @param  list<array<string, mixed>|Throwable>  $queue
     */
    public function __construct(array $queue = [])
    {
        $this->queue = $queue;
    }

    /**
     * @param  array<string, mixed>|Throwable  $outcome
     */
    public function push(array|Throwable $outcome): self
    {
        $this->queue[] = $outcome;

        return $this;
    }

    public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
    {
        $this->calls[] = ['module' => $module, 'action' => $action, 'payload' => $payload, 'idempotent' => $idempotent];

        $outcome = array_shift($this->queue) ?? [];
        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        if (! is_array($outcome)) {
            throw new RuntimeException('RecordingTransport queue holds an unsupported value.');
        }

        return $outcome;
    }

    public function disconnect(): void
    {
        $this->disconnects++;
    }
}
