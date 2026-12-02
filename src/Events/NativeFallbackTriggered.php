<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Events;

use Olgun\RustBridge\Native\NativeExtensionStatus;

/**
 * Dispatched when `rust_bridge.native.backend` is "auto" and the package falls back to the pure
 * PHP GD implementation because the native extension is missing or ABI-incompatible.
 */
final readonly class NativeFallbackTriggered
{
    public function __construct(
        public NativeExtensionStatus $status,
        public string $fallbackBackend = 'php-gd',
    ) {}
}
