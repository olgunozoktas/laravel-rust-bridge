<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use InvalidArgumentException;
use JsonSerializable;
use Olgun\RustBridge\Sidecar\PipelinedExchange;
use Olgun\RustBridge\Sidecar\SidecarTransport;

/**
 * Connection and resilience settings for a named Rust sidecar daemon speaking
 * the Laravel Rust Bridge NDJSON RPC Protocol v1.
 */
final readonly class SidecarEndpointConfig implements JsonSerializable
{
    public ?string $authToken;

    public function __construct(
        public string $endpoint,
        #[\SensitiveParameter]
        ?string $authToken = null,
        public float $connectTimeoutSeconds = 2.0,
        public float $readTimeoutSeconds = 30.0,
        public bool $persistent = true,
        public bool $circuitBreakerEnabled = false,
        public int $circuitBreakerFailureThreshold = 5,
        public float $circuitBreakerCooldownSeconds = 10.0,
        public int $maxResponseBytes = SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES,
        public int $maxBatchCalls = SidecarTransport::DEFAULT_MAX_BATCH_CALLS,
        public int $maxBatchResponseBytes = SidecarTransport::DEFAULT_MAX_BATCH_RESPONSE_BYTES,
    ) {
        if (trim($this->endpoint) === '') {
            throw new InvalidArgumentException('Sidecar endpoint cannot be empty.');
        }

        $trimmedToken = $authToken !== null ? trim($authToken) : null;
        $this->authToken = ($trimmedToken !== null && $trimmedToken !== '') ? $trimmedToken : null;

        PipelinedExchange::validateTimeoutSeconds($this->connectTimeoutSeconds, 'Sidecar connectTimeoutSeconds');
        PipelinedExchange::validateTimeoutSeconds($this->readTimeoutSeconds, 'Sidecar readTimeoutSeconds');
        PipelinedExchange::validateTimeoutSeconds($this->circuitBreakerCooldownSeconds, 'Sidecar circuitBreakerCooldownSeconds');

        if ($this->maxResponseBytes < SidecarTransport::MIN_MAX_RESPONSE_BYTES || $this->maxResponseBytes > SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'Sidecar maxResponseBytes must be between %d and %d.',
                SidecarTransport::MIN_MAX_RESPONSE_BYTES,
                SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES,
            ));
        }

        if ($this->maxBatchCalls < 1 || $this->maxBatchCalls > SidecarTransport::MAX_ALLOWED_BATCH_CALLS) {
            throw new InvalidArgumentException(sprintf(
                'Sidecar maxBatchCalls must be between 1 and %d.',
                SidecarTransport::MAX_ALLOWED_BATCH_CALLS,
            ));
        }

        if ($this->maxBatchResponseBytes < SidecarTransport::MIN_MAX_RESPONSE_BYTES || $this->maxBatchResponseBytes > SidecarTransport::MAX_ALLOWED_BATCH_RESPONSE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'Sidecar maxBatchResponseBytes must be between %d and %d.',
                SidecarTransport::MIN_MAX_RESPONSE_BYTES,
                SidecarTransport::MAX_ALLOWED_BATCH_RESPONSE_BYTES,
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(
        #[\SensitiveParameter]
        array $config,
    ): self {
        $rawToken = $config['auth_token'] ?? null;
        $authToken = is_string($rawToken) && trim($rawToken) !== '' ? trim($rawToken) : null;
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
            maxBatchResponseBytes: (int) ($config['max_batch_response_bytes'] ?? SidecarTransport::DEFAULT_MAX_BATCH_RESPONSE_BYTES),
        );
    }

    public function hasAuthToken(): bool
    {
        return $this->authToken !== null;
    }

    /**
     * Compares all endpoint, auth, timeout, limit, and circuit-breaker settings using constant-time
     * comparison (`hash_equals`) when both auth tokens are present.
     */
    public function equals(self $other): bool
    {
        $tokensEqual = match (true) {
            $this->authToken === null && $other->authToken === null => true,
            $this->authToken !== null && $other->authToken !== null => hash_equals($this->authToken, $other->authToken),
            default => false,
        };

        return $tokensEqual
            && $this->endpoint === $other->endpoint
            && $this->connectTimeoutSeconds === $other->connectTimeoutSeconds
            && $this->readTimeoutSeconds === $other->readTimeoutSeconds
            && $this->persistent === $other->persistent
            && $this->circuitBreakerEnabled === $other->circuitBreakerEnabled
            && $this->circuitBreakerFailureThreshold === $other->circuitBreakerFailureThreshold
            && $this->circuitBreakerCooldownSeconds === $other->circuitBreakerCooldownSeconds
            && $this->maxResponseBytes === $other->maxResponseBytes
            && $this->maxBatchCalls === $other->maxBatchCalls
            && $this->maxBatchResponseBytes === $other->maxBatchResponseBytes;
    }

    /**
     * Redacts the shared auth token during JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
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
            'maxBatchResponseBytes' => $this->maxBatchResponseBytes,
        ];
    }
}
