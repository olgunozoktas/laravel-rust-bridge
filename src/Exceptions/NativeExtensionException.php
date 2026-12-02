<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Exceptions;

use Throwable;

final class NativeExtensionException extends RustBridgeException
{
    public static function missingExtension(string $extension): self
    {
        $buildHint = $extension === 'laravel_rust_bridge'
            ? 'Build the extension with `cargo build --release -p laravel-rust-bridge-ext` and enable it in php.ini'
            : sprintf('Install and enable the native PHP extension "%s" in php.ini', $extension);

        return new self(
            sprintf(
                'Native Rust extension "%s" is not loaded in PHP %s (backend mode is "native"). '
                .'%s, or set backend mode to "auto" to allow a PHP fallback.',
                $extension,
                PHP_VERSION,
                $buildHint,
            ),
            [
                'extension' => $extension,
                'php_version' => PHP_VERSION,
                'reason' => 'extension_not_loaded',
            ],
        );
    }

    public static function missingSymbol(string $extension, string $function): self
    {
        return new self(
            sprintf(
                'Native Rust extension "%s" is loaded, but required function "%s" is missing. '
                .'Rebuild the extension from the matching package release.',
                $extension,
                $function,
            ),
            [
                'extension' => $extension,
                'missing_function' => $function,
                'reason' => 'missing_symbol',
            ],
        );
    }

    public static function incompatibleAbi(
        string $extension,
        int $expectedAbiVersion,
        int $actualAbiVersion,
        ?string $extensionVersion = null,
    ): self {
        return new self(
            sprintf(
                'Native Rust extension "%s" (version %s) reports ABI version %d, but this package requires ABI version %d. '
                .'Rebuild and reinstall the native extension from the matching package version, or set `rust_bridge.native.backend` to "auto".',
                $extension,
                $extensionVersion ?? 'unknown',
                $actualAbiVersion,
                $expectedAbiVersion,
            ),
            [
                'extension' => $extension,
                'extension_version' => $extensionVersion,
                'expected_abi_version' => $expectedAbiVersion,
                'actual_abi_version' => $actualAbiVersion,
                'reason' => 'abi_mismatch',
            ],
        );
    }

    public static function invalidMode(string $mode): self
    {
        return new self(
            sprintf(
                'Invalid rust_bridge.native.backend value "%s". Expected one of: auto, native, php.',
                $mode,
            ),
            [
                'configured_mode' => $mode,
                'allowed_modes' => ['auto', 'native', 'php'],
            ],
        );
    }

    public static function processingFailed(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Native Rust processing failed: %s', $reason),
            ['reason' => $reason],
            0,
            $previous,
        );
    }

    public static function missingFallback(string $moduleName, string $extension): self
    {
        return new self(
            sprintf(
                'Native module "%s" has no pure PHP fallback registered and native extension "%s" is unavailable.',
                $moduleName,
                $extension,
            ),
            [
                'module' => $moduleName,
                'extension' => $extension,
                'reason' => 'no_php_fallback',
            ],
        );
    }
}
