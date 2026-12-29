<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Modules;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Contracts\SidecarTransportInterface;
use Olgun\RustBridge\Data\ModuleDiagnostic;

/**
 * Polymorphic strategy descriptor for any out-of-process async Rust module running inside
 * either the default sidecar or a third-party package's dedicated sidecar daemon.
 */
final readonly class SidecarModuleDefinition implements RustModuleDefinition
{
    /**
     * @param  class-string|null  $contract  Optional interface FQCN to bind in the Laravel container.
     * @param  Closure(Application, SidecarTransportInterface): object  $factory
     * @param  string|Closure(Application): string  $sidecarConnection
     */
    public function __construct(
        public string $name,
        public Closure $factory,
        public ?string $contract = null,
        public string|Closure $sidecarConnection = 'default',
        public ?string $package = null,
    ) {
        if (trim($this->name) === '') {
            throw new InvalidArgumentException('Sidecar module name cannot be empty.');
        }

        if (is_string($this->sidecarConnection) && trim($this->sidecarConnection) === '') {
            throw new InvalidArgumentException('Sidecar connection name cannot be empty.');
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    public function transport(): string
    {
        return 'sidecar';
    }

    public function contract(): ?string
    {
        return $this->contract;
    }

    public function package(): ?string
    {
        return $this->package;
    }

    public function resolveSidecarConnection(Application $app): string
    {
        $resolved = $this->sidecarConnection instanceof Closure
            ? ($this->sidecarConnection)($app)
            : $this->sidecarConnection;

        if (! is_string($resolved) || trim($resolved) === '') {
            throw new InvalidArgumentException('Sidecar connection name cannot be empty.');
        }

        return trim($resolved);
    }

    public function resolve(Application $app, BridgeContext $context): object
    {
        $connection = $this->resolveSidecarConnection($app);
        $transport = $context->sidecars->connection($connection, $app);

        return ($this->factory)($app, $transport);
    }

    public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
    {
        $connection = $this->resolveSidecarConnection($app);
        $health = $context->sidecarHealth($connection);

        if (! $context->probeSidecars) {
            $status = 'configured';
            $detail = sprintf('sidecar:%s (probe skipped)', $connection);
        } elseif (is_array($health)) {
            $advertised = is_array($health['modules'] ?? null) ? $health['modules'] : [];
            $found = in_array($this->name, $advertised, true);
            $status = $found ? 'ready' : 'not advertised';
            $detail = sprintf('sidecar:%s (v%s)', $connection, (string) ($health['sidecar_version'] ?? 'unknown'));
        } else {
            $status = 'unreachable';
            $detail = sprintf('sidecar:%s unreachable', $connection);
        }

        return new ModuleDiagnostic(
            name: $this->name,
            transport: $this->transport(),
            package: $this->package,
            contract: $this->contract,
            status: $status,
            detail: $detail,
        );
    }
}
