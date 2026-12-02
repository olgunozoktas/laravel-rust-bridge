<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Native;

use Closure;
use Olgun\RustBridge\Exceptions\NativeExtensionException;

final class NativeExtensionDetector
{
    /** @var list<string> */
    private const array REQUIRED_FUNCTIONS = [
        'laravel_rust_bridge_version',
        'laravel_rust_bridge_abi_version',
        'laravel_rust_bridge_generate_webp_variants',
    ];

    private ?NativeExtensionStatus $cachedStatus = null;

    /**
     * @param  (Closure(string): bool)|null  $extensionLoadedProbe
     * @param  (Closure(string): bool)|null  $functionExistsProbe
     * @param  (Closure(): int)|null  $abiVersionProbe
     * @param  (Closure(): string)|null  $versionProbe
     */
    public function __construct(
        private readonly string $extensionName = 'laravel_rust_bridge',
        private readonly int $expectedAbiVersion = 1,
        private readonly ?Closure $extensionLoadedProbe = null,
        private readonly ?Closure $functionExistsProbe = null,
        private readonly ?Closure $abiVersionProbe = null,
        private readonly ?Closure $versionProbe = null,
    ) {}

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

        foreach (self::REQUIRED_FUNCTIONS as $function) {
            if (! $this->hasFunction($function)) {
                return $this->cachedStatus = new NativeExtensionStatus(
                    extension: $this->extensionName,
                    loaded: true,
                    compatible: false,
                    version: $this->hasFunction('laravel_rust_bridge_version') ? $this->readVersion() : null,
                    abiVersion: null,
                    expectedAbiVersion: $this->expectedAbiVersion,
                    reason: 'missing_symbol:'.$function,
                );
            }
        }

        $version = $this->readVersion();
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

    private function readAbiVersion(): int
    {
        if ($this->abiVersionProbe !== null) {
            return (int) ($this->abiVersionProbe)();
        }

        /** @var int $abi */
        $abi = \laravel_rust_bridge_abi_version();

        return $abi;
    }

    private function readVersion(): string
    {
        if ($this->versionProbe !== null) {
            return (string) ($this->versionProbe)();
        }

        /** @var string $version */
        $version = \laravel_rust_bridge_version();

        return $version;
    }
}
