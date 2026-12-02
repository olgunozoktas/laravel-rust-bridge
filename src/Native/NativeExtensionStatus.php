<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Native;

final readonly class NativeExtensionStatus
{
    public function __construct(
        public string $extension,
        public bool $loaded,
        public bool $compatible,
        public ?string $version,
        public ?int $abiVersion,
        public int $expectedAbiVersion,
        public ?string $reason = null,
    ) {}
}
