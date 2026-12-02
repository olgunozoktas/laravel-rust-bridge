<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Native;

use Closure;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Exceptions\NativeExtensionException;

/**
 * Inspects and ABI-verifies any compiled native Rust PHP extension (built-in or third-party).
 */
final class NativeExtensionDetector
{
    /** @var list<string> */
    private const array DEFAULT_BUNDLED_FUNCTIONS = [
        'laravel_rust_bridge_version',
        'laravel_rust_bridge_abi_version',
        'laravel_rust_bridge_generate_webp_variants',
    ];

    /** @var list<string> */
    private readonly array $requiredFunctions;

    private readonly ?string $versionFunction;

    private readonly ?string $abiVersionFunction;

    private ?NativeExtensionStatus $cachedStatus = null;

    /**
     * @param  (Closure(string): bool)|null  $extensionLoadedProbe
     * @param  (Closure(string): bool)|null  $functionExistsProbe
     * @param  (Closure(): int)|null  $abiVersionProbe
     * @param  (Closure(): string)|null  $versionProbe
     * @param  list<string>|null  $requiredFunctions
     */
    public function __construct(
        private readonly string $extensionName = 'laravel_rust_bridge',
        private readonly int $expectedAbiVersion = 1,
        private readonly ?Closure $extensionLoadedProbe = null,
        private readonly ?Closure $functionExistsProbe = null,
        private readonly ?Closure $abiVersionProbe = null,
        private readonly ?Closure $versionProbe = null,
        ?array $requiredFunctions = null,
        ?string $versionFunction = 'laravel_rust_bridge_version',
        ?string $abiVersionFunction = 'laravel_rust_bridge_abi_version',
    ) {
        $this->requiredFunctions = $requiredFunctions ?? self::DEFAULT_BUNDLED_FUNCTIONS;
        $this->versionFunction = $versionFunction !== null && $versionFunction !== '' ? $versionFunction : null;
        $this->abiVersionFunction = $abiVersionFunction !== null && $abiVersionFunction !== '' ? $abiVersionFunction : null;
    }

    /**
     * Builds a detector from a reusable NativeExtensionSpec (recommended for third-party extensions).
     *
     * @param  (Closure(string): bool)|null  $extensionLoadedProbe
     * @param  (Closure(string): bool)|null  $functionExistsProbe
     * @param  (Closure(): int)|null  $abiVersionProbe
     * @param  (Closure(): string)|null  $versionProbe
     */
    public static function fromSpec(
        NativeExtensionSpec $spec,
        ?Closure $extensionLoadedProbe = null,
        ?Closure $functionExistsProbe = null,
        ?Closure $abiVersionProbe = null,
        ?Closure $versionProbe = null,
    ): self {
        return new self(
            extensionName: $spec->extensionName,
            expectedAbiVersion: $spec->expectedAbiVersion,
            extensionLoadedProbe: $extensionLoadedProbe,
            functionExistsProbe: $functionExistsProbe,
            abiVersionProbe: $abiVersionProbe,
            versionProbe: $versionProbe,
            requiredFunctions: $spec->allRequiredFunctions(),
            versionFunction: $spec->versionFunction,
            abiVersionFunction: $spec->abiVersionFunction,
        );
    }

    public function extensionName(): string
    {
        return $this->extensionName;
    }

    public function inspect(): NativeExtensionStatus
    {
        if ($this->cachedStatus !== null) {
            return $this->cachedStatus;
        }

        if (! $this->isLoaded()) {
            return $this->cachedStatus = new NativeExtensionStatus(
                extension: $this->extensionName,
                loaded: false,
                compatible: false,
                version: null,
                abiVersion: null,
                expectedAbiVersion: $this->expectedAbiVersion,
                reason: 'extension_not_loaded',
            );
        }

        foreach ($this->requiredFunctions as $function) {
            if (! $this->hasFunction($function)) {
                return $this->cachedStatus = new NativeExtensionStatus(
                    extension: $this->extensionName,
                    loaded: true,
                    compatible: false,
                    version: $this->canReadVersion() ? $this->readVersion() : null,
                    abiVersion: null,
                    expectedAbiVersion: $this->expectedAbiVersion,
                    reason: 'missing_symbol:'.$function,
                );
            }
        }

        $version = $this->canReadVersion() ? $this->readVersion() : null;

        if (! $this->canReadAbiVersion()) {
            return $this->cachedStatus = new NativeExtensionStatus(
                extension: $this->extensionName,
                loaded: true,
                compatible: true,
                version: $version,
                abiVersion: null,
                expectedAbiVersion: $this->expectedAbiVersion,
                reason: null,
            );
        }

        $abiVersion = $this->readAbiVersion();

        if ($abiVersion !== $this->expectedAbiVersion) {
            return $this->cachedStatus = new NativeExtensionStatus(
                extension: $this->extensionName,
                loaded: true,
                compatible: false,
                version: $version,
                abiVersion: $abiVersion,
                expectedAbiVersion: $this->expectedAbiVersion,
                reason: 'abi_mismatch',
            );
        }

        return $this->cachedStatus = new NativeExtensionStatus(
            extension: $this->extensionName,
            loaded: true,
            compatible: true,
            version: $version,
            abiVersion: $abiVersion,
            expectedAbiVersion: $this->expectedAbiVersion,
            reason: null,
        );
    }

    /**
     * @throws NativeExtensionException
     */
    public function assertCompatible(): NativeExtensionStatus
    {
        $status = $this->inspect();

        if (! $status->loaded) {
            throw NativeExtensionException::missingExtension($this->extensionName);
        }

        if ($status->reason !== null && str_starts_with($status->reason, 'missing_symbol:')) {
            $missingFunction = substr($status->reason, strlen('missing_symbol:'));

            throw NativeExtensionException::missingSymbol($this->extensionName, $missingFunction);
        }

        if (! $status->compatible) {
            throw NativeExtensionException::incompatibleAbi(
                extension: $this->extensionName,
                expectedAbiVersion: $this->expectedAbiVersion,
                actualAbiVersion: $status->abiVersion ?? -1,
                extensionVersion: $status->version,
            );
        }

        return $status;
    }

    private function isLoaded(): bool
    {
        if ($this->extensionLoadedProbe !== null) {
            return (bool) ($this->extensionLoadedProbe)($this->extensionName);
        }

        return extension_loaded($this->extensionName);
    }

    private function hasFunction(string $function): bool
    {
        if ($this->functionExistsProbe !== null) {
            return (bool) ($this->functionExistsProbe)($function);
        }

        return function_exists($function);
    }

    private function canReadAbiVersion(): bool
    {
        if ($this->abiVersionProbe !== null) {
            return true;
        }

        return $this->abiVersionFunction !== null && function_exists($this->abiVersionFunction);
    }

    private function canReadVersion(): bool
    {
        if ($this->versionProbe !== null) {
            return true;
        }

        return $this->versionFunction !== null && function_exists($this->versionFunction);
    }

    private function readAbiVersion(): int
    {
        if ($this->abiVersionProbe !== null) {
            return (int) ($this->abiVersionProbe)();
        }

        /** @var callable(): int $fn */
        $fn = $this->abiVersionFunction;

        return (int) $fn();
    }

    private function readVersion(): string
    {
        if ($this->versionProbe !== null) {
            return (string) ($this->versionProbe)();
        }

        /** @var callable(): string $fn */
        $fn = $this->versionFunction;

        return (string) $fn();
    }
}
