<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Modules\NativeModuleDefinition;
use Olgun\RustBridge\Native\NativeExtensionDetector;

/**
 * Example standalone ServiceProvider showing how a separate native ext-php-rs extension
 * (`laravel_rust_image_variants`) integrates with the pure Laravel Rust Bridge core.
 */
final class ImageVariantsServiceProvider extends ServiceProvider
{
    public const MODULE_NAME = 'image-variants';

    public const EXTENSION_NAME = 'laravel_rust_image_variants';

    public const EXPECTED_ABI_VERSION = 1;

    public static function extensionSpec(): NativeExtensionSpec
    {
        return NativeExtensionSpec::forExtension(
            extensionName: self::EXTENSION_NAME,
            expectedAbiVersion: self::EXPECTED_ABI_VERSION,
            requiredFunctions: ['laravel_rust_image_variants_generate_webp_variants'],
        );
    }

    public function register(): void
    {
        // Use bind() instead of singleton() so Octane sandbox clones never inherit a cached root
        // validator/generator when per-request config overrides `rust_bridge.image_variants.limits.*`.
        // Root resolution is still memoized by BridgeManager::module().
        $this->app->bind(ImageInputValidator::class, function (Application $app): ImageInputValidator {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            return new ImageInputValidator(
                maxInputBytes: (int) $config->get('rust_bridge.image_variants.limits.max_input_bytes', ImageInputValidator::DEFAULT_MAX_INPUT_BYTES),
                maxSourceWidth: (int) $config->get('rust_bridge.image_variants.limits.max_source_width', ImageVariantGenerator::MAX_DIMENSION),
                maxSourceHeight: (int) $config->get('rust_bridge.image_variants.limits.max_source_height', ImageVariantGenerator::MAX_DIMENSION),
                maxSourcePixels: (int) $config->get('rust_bridge.image_variants.limits.max_source_pixels', ImageInputValidator::DEFAULT_MAX_SOURCE_PIXELS),
                maxVariants: (int) $config->get('rust_bridge.image_variants.limits.max_variants', ImageInputValidator::DEFAULT_MAX_VARIANTS),
                maxTotalOutputPixels: (int) $config->get('rust_bridge.image_variants.limits.max_total_output_pixels', ImageInputValidator::DEFAULT_MAX_TOTAL_OUTPUT_PIXELS),
            );
        });

        $this->app->bind(GdImageVariantGenerator::class, function (Application $app): GdImageVariantGenerator {
            return new GdImageVariantGenerator($app->make(ImageInputValidator::class));
        });
    }

    public function boot(BridgeManager $bridge): void
    {
        $bridge->registerNativeModule(new NativeModuleDefinition(
            name: self::MODULE_NAME,
            extension: self::extensionSpec(),
            nativeFactory: static fn (Application $app, NativeExtensionDetector $detector): object => new NativeImageVariantGenerator(
                detector: $detector,
                validator: $app->make(ImageInputValidator::class),
            ),
            fallbackFactory: static fn (Application $app): object => $app->make(GdImageVariantGenerator::class),
            contract: ImageVariantGenerator::class,
            mode: static function (Application $app): BackendMode {
                /** @var ConfigRepository $config */
                $config = $app->make('config');
                $raw = $config->get('rust_bridge.image_variants.backend')
                    ?? $config->get('rust_bridge.native.backend', BackendMode::Auto->value);

                return BackendMode::fromConfig($raw);
            },
            package: 'examples/image-variants',
        ));
    }
}
