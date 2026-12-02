<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Data;

/**
 * Runtime status summary for a registered built-in or third-party Rust module.
 */
final readonly class ModuleDiagnostic
{
    public function __construct(
        public string $name,
        public string $transport,
        public ?string $package,
        public ?string $contract,
        public string $status,
        public string $detail,
    ) {}
}
