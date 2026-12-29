<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Support;

use Closure;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\SidecarPipelineInterface;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarReply;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

use Olgun\RustBridge\Sidecar\PipelinedExchange;

/**
 * Decorator protecting PHP-FPM / Horizon workers from repeated connection timeouts when the
 * sidecar is down. Opens after consecutive transport failures and probes recovery after cooldown.
 *
 * A pipelined batch (`callMany()`) counts as one attempt: a transport failure in any of its replies is one failure.
 */
final class CircuitBreakerTransport implements SidecarPipelineInterface
{
    private int $consecutiveFailures = 0;

    private ?float $openedUntil = null;

    private bool $halfOpenProbeInFlight = false;

    /**
     * @param  (Closure(): float)|null  $clock  Monotonic or epoch seconds provider for deterministic testing.
     */
    public function __construct(
        private readonly SidecarTransportInterface $inner,
        private readonly int $failureThreshold = 5,
        private readonly float $cooldownSeconds = 10.0,
        private readonly ?Closure $clock = null,
    ) {
        PipelinedExchange::validateTimeoutSeconds($this->cooldownSeconds, 'CircuitBreakerTransport cooldownSeconds');
    }

    public function call(
        string $module,
        string $action,
        #[\SensitiveParameter]
        array $payload = [],
        bool $idempotent = false,
    ): array {
        $now = $this->now();
        $isProbe = $this->guardCircuitOrAcquireProbe($module, $action, $now);

        try {
            $result = $this->inner->call($module, $action, $payload, $idempotent);
            $this->reset();

            return $result;
        } catch (SidecarTransportException $exception) {
            // Only trip the circuit on transport/availability failures, never on RPC errors or local validation errors.
            // Any error proving the live sidecar responded resets both HALF-OPEN and CLOSED consecutive failure counts;
            // local pre-send invalidRequest errors never reset circuit state.
            if ($exception->isTransportFailure()) {
                $this->inner->disconnect();
                $this->recordFailure($this->now(), $isProbe);
            } elseif ($exception->provesSidecarReachable()) {
                $this->reset();
            }

            throw $exception;
        } finally {
            if ($isProbe) {
                $this->halfOpenProbeInFlight = false;
            }
        }
    }

    /**
     * @param  list<SidecarCall>  $calls
     * @return list<SidecarReply>
     */
    public function callMany(
        #[\SensitiveParameter]
        array $calls,
        bool $idempotent = false,
    ): array {
        $calls = array_values($calls);
        if ($calls === []) {
            return [];
        }

        foreach ($calls as $index => $call) {
            if (! $call instanceof SidecarCall) {
                throw new InvalidArgumentException(sprintf('callMany() item %d is not a %s.', $index, SidecarCall::class));
            }
        }

        $now = $this->now();
        $isProbe = $this->guardCircuitOrAcquireProbe($calls[0]->module, $calls[0]->action, $now);

        try {
            $replies = $this->inner instanceof SidecarPipelineInterface
                ? $this->inner->callMany($calls, $idempotent)
                : $this->callOneByOne($calls, $idempotent);

            $sidecarContacted = false;
            foreach ($replies as $reply) {
                $error = $reply->error();
                if ($error === null) {
                    $sidecarContacted = true;
                } elseif ($error->isTransportFailure()) {
                    $this->inner->disconnect();
                    $this->recordFailure($this->now(), $isProbe);

                    return $replies;
                } elseif ($error->provesSidecarReachable()) {
                    $sidecarContacted = true;
                }
            }

            if ($sidecarContacted) {
                $this->reset();
            }

            return $replies;
        } catch (SidecarTransportException $exception) {
            if ($exception->isTransportFailure()) {
                $this->inner->disconnect();
                $this->recordFailure($this->now(), $isProbe);
            } elseif ($exception->provesSidecarReachable()) {
                $this->reset();
            }

            throw $exception;
        } finally {
            if ($isProbe) {
                $this->halfOpenProbeInFlight = false;
            }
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
        $this->halfOpenProbeInFlight = false;
    }

    /**
     * Guarantees the failure threshold is always at least 1 (formally verified by AnTT).
     *
     * @antt requires: threshold >= 0
     * @antt ensures: result >= 1 && result >= threshold
     */
    public static function effectiveFailureThreshold(int $threshold): int
    {
        return $threshold < 1 ? 1 : $threshold;
    }

    private function guardCircuitOrAcquireProbe(string $module, string $action, float $now): bool
    {
        if ($this->openedUntil === null) {
            return false;
        }

        if ($now < $this->openedUntil) {
            throw SidecarTransportException::circuitOpen($module, $action, max(0.0, $this->openedUntil - $now));
        }

        if ($this->halfOpenProbeInFlight) {
            throw SidecarTransportException::circuitOpen($module, $action, 0.1);
        }

        $this->halfOpenProbeInFlight = true;

        return true;
    }

    private function recordFailure(float $now, bool $isProbe = false): void
    {
        $this->consecutiveFailures++;

        if ($isProbe || $this->consecutiveFailures >= self::effectiveFailureThreshold(max(0, $this->failureThreshold))) {
            $this->openedUntil = $now + max(0.1, $this->cooldownSeconds);
        }
    }

    /**
     * Runs the calls one after another on an inner transport that cannot pipeline. After a transport failure, the
     * later calls are not sent: each gets the same failure.
     *
     * @param  list<SidecarCall>  $calls
     * @return list<SidecarReply>
     */
    private function callOneByOne(
        #[\SensitiveParameter]
        array $calls,
        bool $idempotent,
    ): array {
        $replies = [];
        $transportFailure = null;

        foreach ($calls as $call) {
            if ($transportFailure !== null) {
                $replies[] = SidecarReply::failure($transportFailure);

                continue;
            }

            try {
                $replies[] = SidecarReply::success($this->inner->call($call->module, $call->action, $call->payload, $idempotent));
            } catch (SidecarTransportException $exception) {
                $replies[] = SidecarReply::failure($exception);
                if ($exception->isTransportFailure()) {
                    $transportFailure = $exception;
                }
            }
        }

        return $replies;
    }

    private function now(): float
    {
        if ($this->clock !== null) {
            $value = (float) ($this->clock)();
            if (! is_finite($value)) {
                throw new InvalidArgumentException('CircuitBreakerTransport clock must return a finite float.');
            }

            return $value;
        }

        return hrtime(true) / 1_000_000_000;
    }
}
