<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Modules;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Native\NativeExtensionDetector;

/**
 * Polymorphic strategy descriptor for any in-process native Rust module (ext-php-rs).
 *
 * Third-party Composer packages shipping their own compiled Rust PHP extension can
 * register a NativeModuleDefinition with RustBridge::registerNativeModule() to get
 * automatic auto/native/php selection, ABI verification, fallback events, container
 * binding, and `php artisan rust-bridge:status` visibility.
 */
final readonly class NativeModuleDefinition implements RustModuleDefinition
{
    /** @var BackendMode|Closure(Application): (BackendMode|string) */
    private BackendMode|Closure $modeResolver;

    /**
     * @param  class-string|null  $contract  Optional interface FQCN to bind in the Laravel container.
     * @param  Closure(Application, NativeExtensionDetector): object  $nativeFactory
     * @param  (Closure(Application): object)|null  $fallbackFactory
     * @param  BackendMode|string|Closure(Application): (BackendMode|string)  $mode
     */
    public function __construct(
        public string $name,
        public NativeExtensionSpec $extension,
        public Closure $nativeFactory,
        public ?Closure $fallbackFactory = null,
        public ?string $contract = null,
        BackendMode|string|Closure $mode = BackendMode::Auto,
        public ?string $package = null,
    ) {
        if (trim($this->name) === '') {
            throw new InvalidArgumentException('Native module name cannot be empty.');
        }

        $this->modeResolver = $mode instanceof Closure
            ? $mode
            : ($mode instanceof BackendMode ? $mode : BackendMode::fromConfig($mode));
    }

    public function name(): string
    {
        return $this->name;
    }

    public function transport(): string
    {
        return 'native';
    }

    public function contract(): ?string
    {
        return $this->contract;
    }

    public function package(): ?string
    {
        return $this->package;
    }

    public function resolveBackendMode(Application $app): BackendMode
    {
        if ($this->modeResolver instanceof BackendMode) {
            return $this->modeResolver;
        }

        $resolved = ($this->modeResolver)($app);

        return $resolved instanceof BackendMode ? $resolved : BackendMode::fromConfig($resolved);
    }

    public function resolve(Application $app, BridgeContext $context): object
    {
        $detector = $context->nativeExtensions->detector($this->extension);
        $mode = $this->resolveBackendMode($app);

        return match ($mode) {
            BackendMode::Native => (function () use ($app, $detector): object {
                $detector->assertCompatible();

                return ($this->nativeFactory)($app, $detector);
            })(),
            BackendMode::Php => $this->fallbackFactory !== null
                ? ($this->fallbackFactory)($app)
                : throw NativeExtensionException::missingFallback($this->name, $this->extension->extensionName),
            BackendMode::Auto => (function () use ($app, $context, $detector): object {
                $status = $detector->inspect();
                if ($status->compatible) {
                    return ($this->nativeFactory)($app, $detector);
                }

                if ($this->fallbackFactory === null) {
                    $detector->assertCompatible();
                }

                $context->nativeExtensions->notifyFallbackOnce($status);

                /** @var Closure(Application): object $fallback */
                $fallback = $this->fallbackFactory;

                return $fallback($app);
            })(),
        };
    }

    public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
    {
        $status = $context->nativeExtensions->detector($this->extension)->inspect();
        $mode = $this->resolveBackendMode($app);

        $active = match ($mode) {
            BackendMode::Php => $this->fallbackFactory !== null ? 'php fallback' : 'unavailable (no fallback)',
            BackendMode::Native => $status->compatible ? 'native' : 'unavailable (native required)',
            BackendMode::Auto => $status->compatible
                ? 'native'
                : ($this->fallbackFactory !== null ? 'php fallback' : 'unavailable'),
        };

        $detail = $status->loaded
            ? sprintf(
                'ext:%s v%s (ABI %s/%d)',
                $status->extension,
                $status->version ?? 'unknown',
                (string) ($status->abiVersion ?? 'n/a'),
                $status->expectedAbiVersion,
            )
            : sprintf('ext:%s not loaded (mode:%s)', $status->extension, $mode->value);

        return new ModuleDiagnostic(
            name: $this->name,
            transport: $this->transport(),
            package: $this->package,
            contract: $this->contract,
            status: $active,
            detail: $detail,
        );
    }
}
