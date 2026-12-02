<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Contracts;

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Modules\BridgeContext;

/**
 * Polymorphic contract for any built-in or third-party Rust module registered in BridgeManager.
 *
 * Implements the Open/Closed Principle: third-party packages can use the bundled
 * NativeModuleDefinition (ext-php-rs) or SidecarModuleDefinition (Tokio NDJSON),
 * or implement RustModuleDefinition directly to introduce a new Rust transport
 * (such as gRPC, FFI, or WebAssembly) without modifying BridgeManager.
 */
interface RustModuleDefinition
{
    /**
     * Unique module slug (for example "laravel-http", "image-variants", or "acme-markdown").
     */
    public function name(): string;

    /**
     * Transport category identifier (for example "native" or "sidecar").
     */
    public function transport(): string;

    /**
     * Optional PHP interface FQCN automatically bound in the Laravel service container.
     *
     * @return class-string|null
     */
    public function contract(): ?string;

    /**
     * Optional Composer package name shown in diagnostics and `php artisan rust-bridge:status`.
     */
    public function package(): ?string;

    /**
     * Resolves the runtime service instance for this module.
     */
    public function resolve(Application $app, BridgeContext $context): object;

    /**
     * Collects a live or static diagnostic summary for this module.
     */
    public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic;
}
