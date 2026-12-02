<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Support;

use Closure;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

/**
 * Decorator protecting PHP-FPM / Horizon workers from repeated connection timeouts when the
 * sidecar is down. Opens after consecutive transport failures and probes recovery after cooldown.
 */
final class CircuitBreakerTransport implements SidecarTransportInterface
{
    private int $consecutiveFailures = 0;

    private ?float $openedUntil = null;

    /**
     * @param  (Closure(): float)|null  $clock  Monotonic or epoch seconds provider for deterministic testing.
     */
    public function __construct(
        private readonly SidecarTransportInterface $inner,
        private readonly int $failureThreshold = 5,
        private readonly float $cooldownSeconds = 10.0,
        private readonly ?Closure $clock = null,
    ) {}

    public function call(string $module, string $action, array $payload = [], bool $idempotent = false): array
    {
        $now = $this->now();

        if ($this->openedUntil !== null && $now < $this->openedUntil) {
            $retryAfter = max(0.0, $this->openedUntil - $now);

            throw SidecarTransportException::circuitOpen($module, $action, $retryAfter);
        }

        try {
            $result = $this->inner->call($module, $action, $payload, $idempotent);
            $this->reset();

            return $result;
        } catch (SidecarTransportException $exception) {
            // Only trip the circuit on transport/availability failures, never on INVALID_INPUT or UNAUTHORIZED RPC replies.
            if ($exception->isTransportFailure()) {
                $this->recordFailure($now);
            }

            throw $exception;
        }
    }

    public function disconnect(): void
    {
        $this->inner->disconnect();
    }

    public function isOpen(): bool
    {
        return $this->openedUntil !== null && $this->now() < $this->openedUntil;
    }

    public function reset(): void
    {
        $this->consecutiveFailures = 0;
        $this->openedUntil = null;
    }

    private function recordFailure(float $now): void
    {
        $this->consecutiveFailures++;

        if ($this->consecutiveFailures >= max(1, $this->failureThreshold)) {
            $this->openedUntil = $now + max(0.1, $this->cooldownSeconds);
        }
    }

    private function now(): float
    {
        if ($this->clock !== null) {
            return (float) ($this->clock)();
        }

        return microtime(true);
    }
}
