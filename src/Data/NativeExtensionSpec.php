<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

use InvalidArgumentException;

/**
 * Declares a compiled native PHP extension (typically built with ext-php-rs) so
 * NativeExtensionDetector and BridgeManager can probe, ABI-verify, and report it.
 *
 * Third-party packages can instantiate this for their own independent `.so`/`.dylib`
 * extensions without modifying or forking laravel-rust-bridge.
 */
final readonly class NativeExtensionSpec
{
    /**
     * @param  list<string>  $requiredFunctions
     */
    public function __construct(
        public string $extensionName,
        public int $expectedAbiVersion = 1,
        public array $requiredFunctions = [],
        public ?string $versionFunction = null,
        public ?string $abiVersionFunction = null,
    ) {
        if (trim($this->extensionName) === '') {
            throw new InvalidArgumentException('Native extension name cannot be empty.');
        }

        if ($this->expectedAbiVersion < 0) {
            throw new InvalidArgumentException('Expected ABI version cannot be negative.');
        }
    }

    /**
     * Creates a spec following the standard `<ext>_version` and `<ext>_abi_version` convention.
     *
     * @param  list<string>  $requiredFunctions
     */
    public static function forExtension(
        string $extensionName,
        int $expectedAbiVersion = 1,
        array $requiredFunctions = [],
    ): self {
        return new self(
            extensionName: $extensionName,
            expectedAbiVersion: $expectedAbiVersion,
            requiredFunctions: array_values(array_unique($requiredFunctions)),
            versionFunction: $extensionName.'_version',
            abiVersionFunction: $extensionName.'_abi_version',
        );
    }

    /**
     * Spec for the bundled `laravel_rust_bridge` native extension.
     */
    public static function bundled(
        string $extensionName = 'laravel_rust_bridge',
        int $expectedAbiVersion = 1,
    ): self {
        return new self(
            extensionName: $extensionName,
            expectedAbiVersion: $expectedAbiVersion,
            requiredFunctions: [
                'laravel_rust_bridge_version',
                'laravel_rust_bridge_abi_version',
                'laravel_rust_bridge_generate_webp_variants',
            ],
            versionFunction: 'laravel_rust_bridge_version',
            abiVersionFunction: 'laravel_rust_bridge_abi_version',
        );
    }

    /**
     * Returns all function symbols that must exist for this extension to be considered valid.
     *
     * @return list<string>
     */
    public function allRequiredFunctions(): array
    {
        $functions = $this->requiredFunctions;

        if ($this->versionFunction !== null && $this->versionFunction !== '') {
            $functions[] = $this->versionFunction;
        }

        if ($this->abiVersionFunction !== null && $this->abiVersionFunction !== '') {
            $functions[] = $this->abiVersionFunction;
        }

        return array_values(array_unique($functions));
    }
}
