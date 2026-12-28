<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use InvalidArgumentException;
use Olgun\RustBridge\Sidecar\SidecarTransport;

/**
 * Connection and resilience settings for a named Rust sidecar daemon speaking
 * the Laravel Rust Bridge NDJSON RPC Protocol v1.
 */
final readonly class SidecarEndpointConfig
{
    public function __construct(
        public string $endpoint,
        #[\SensitiveParameter]
        public ?string $authToken = null,
        public float $connectTimeoutSeconds = 2.0,
        public float $readTimeoutSeconds = 30.0,
        public bool $persistent = true,
        public bool $circuitBreakerEnabled = false,
        public int $circuitBreakerFailureThreshold = 5,
        public float $circuitBreakerCooldownSeconds = 10.0,
        public int $maxResponseBytes = SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES,
        public int $maxBatchCalls = SidecarTransport::DEFAULT_MAX_BATCH_CALLS,
    ) {
        if (trim($this->endpoint) === '') {
            throw new InvalidArgumentException('Sidecar endpoint cannot be empty.');
        }

        if (! is_finite($this->connectTimeoutSeconds)) {
            throw new InvalidArgumentException('Sidecar connectTimeoutSeconds must be a finite float.');
        }

        if (! is_finite($this->readTimeoutSeconds)) {
            throw new InvalidArgumentException('Sidecar readTimeoutSeconds must be a finite float.');
        }

        if (! is_finite($this->circuitBreakerCooldownSeconds)) {
            throw new InvalidArgumentException('Sidecar circuitBreakerCooldownSeconds must be a finite float.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $rawToken = $config['auth_token'] ?? null;
        $authToken = is_string($rawToken) && trim($rawToken) !== '' ? $rawToken : null;
        $breaker = is_array($config['circuit_breaker'] ?? null) ? $config['circuit_breaker'] : [];

        return new self(
            endpoint: (string) ($config['endpoint'] ?? 'tcp://127.0.0.1:7878'),
            authToken: $authToken,
            connectTimeoutSeconds: (float) ($config['connect_timeout_seconds'] ?? 2.0),
            readTimeoutSeconds: (float) ($config['read_timeout_seconds'] ?? 30.0),
            persistent: (bool) ($config['persistent'] ?? true),
            circuitBreakerEnabled: (bool) ($breaker['enabled'] ?? ($config['circuit_breaker_enabled'] ?? false)),
            circuitBreakerFailureThreshold: (int) ($breaker['failure_threshold'] ?? ($config['circuit_breaker_failure_threshold'] ?? 5)),
            circuitBreakerCooldownSeconds: (float) ($breaker['cooldown_seconds'] ?? ($config['circuit_breaker_cooldown_seconds'] ?? 10.0)),
            maxResponseBytes: (int) ($config['max_response_bytes'] ?? SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES),
            maxBatchCalls: (int) ($config['max_batch_calls'] ?? SidecarTransport::DEFAULT_MAX_BATCH_CALLS),
        );
    }

    public function hasAuthToken(): bool
    {
        return $this->authToken !== null && trim($this->authToken) !== '';
    }

    /**
     * Redacts the shared auth token in dumps and error traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'authToken' => $this->hasAuthToken() ? '[REDACTED]' : null,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'readTimeoutSeconds' => $this->readTimeoutSeconds,
            'persistent' => $this->persistent,
            'circuitBreakerEnabled' => $this->circuitBreakerEnabled,
            'circuitBreakerFailureThreshold' => $this->circuitBreakerFailureThreshold,
            'circuitBreakerCooldownSeconds' => $this->circuitBreakerCooldownSeconds,
            'maxResponseBytes' => $this->maxResponseBytes,
            'maxBatchCalls' => $this->maxBatchCalls,
        ];
    }
}
