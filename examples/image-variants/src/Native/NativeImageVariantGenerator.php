<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Native;

use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Data\ImageVariant;
use Olgun\RustBridge\Examples\ImageVariants\Data\ImageVariantBatch;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Throwable;

final class NativeImageVariantGenerator implements ImageVariantGenerator
{
    private readonly ImageInputValidator $validator;

    /** @var array<string, int>|null */
    private readonly ?array $customLimitsPayload;

    public function __construct(
        private readonly NativeExtensionDetector $detector,
        ?ImageInputValidator $validator = null,
    ) {
        $this->validator = $validator ?? new ImageInputValidator;
        $this->customLimitsPayload = $this->hasCustomLimits($this->validator)
            ? [
                'max_input_bytes' => $this->validator->maxInputBytes,
                'max_source_width' => $this->validator->maxSourceWidth,
                'max_source_height' => $this->validator->maxSourceHeight,
                'max_source_pixels' => $this->validator->maxSourcePixels,
                'max_variants' => $this->validator->maxVariants,
                'max_total_output_pixels' => $this->validator->maxTotalOutputPixels,
            ]
            : null;
    }

    public function generateWebpVariants(
        string $imageBytes,
        array $widths = self::DEFAULT_WIDTHS,
        int $quality = self::DEFAULT_QUALITY,
        int $effort = self::DEFAULT_EFFORT,
    ): ImageVariantBatch {
        $status = $this->detector->assertCompatible();
        $this->validator->validateParameters($imageBytes, $widths, $quality, $effort);

        $widthList = array_is_list($widths) ? $widths : array_values($widths);

        try {
            /** @var array{source_width: int, source_height: int, variants: array<int, array{width: int, height: int, bytes: string, size_bytes: int}>} $raw */
            $raw = $this->customLimitsPayload === null
                ? \laravel_rust_image_variants_generate_webp_variants($imageBytes, $widthList, $quality, $effort)
                : \laravel_rust_image_variants_generate_webp_variants($imageBytes, $widthList, $quality, $effort, $this->customLimitsPayload);
        } catch (Throwable $exception) {
            $message = $exception->getMessage();

            if (str_starts_with($message, 'INVALID_INPUT:')) {
                throw new InvalidImageInputException(
                    trim(substr($message, strlen('INVALID_INPUT:'))),
                    ['backend' => $this->backendName()],
                    0,
                    $exception,
                );
            }

            if (str_starts_with($message, 'PROCESSING_ERROR:')) {
                throw NativeExtensionException::processingFailed(
                    trim(substr($message, strlen('PROCESSING_ERROR:'))),
                    $exception,
                );
            }

            throw NativeExtensionException::processingFailed($message, $exception);
        }

        $variants = [];
        foreach ($raw['variants'] as $width => $entry) {
            $bytes = (string) $entry['bytes'];
            $variants[(int) $width] = new ImageVariant(
                width: (int) $entry['width'],
                height: (int) $entry['height'],
                bytes: $bytes,
                sizeBytes: isset($entry['size_bytes']) ? (int) $entry['size_bytes'] : strlen($bytes),
            );
        }

        return new ImageVariantBatch(
            sourceWidth: (int) $raw['source_width'],
            sourceHeight: (int) $raw['source_height'],
            variants: $variants,
            backend: $this->backendName(),
            extensionVersion: $status->version,
        );
    }

    public function backendName(): string
    {
        return 'native';
    }

    private function hasCustomLimits(ImageInputValidator $validator): bool
    {
        return $validator->maxInputBytes !== ImageInputValidator::DEFAULT_MAX_INPUT_BYTES
            || $validator->maxSourceWidth !== ImageVariantGenerator::MAX_DIMENSION
            || $validator->maxSourceHeight !== ImageVariantGenerator::MAX_DIMENSION
            || $validator->maxSourcePixels !== ImageInputValidator::DEFAULT_MAX_SOURCE_PIXELS
            || $validator->maxVariants !== ImageInputValidator::DEFAULT_MAX_VARIANTS
            || $validator->maxTotalOutputPixels !== ImageInputValidator::DEFAULT_MAX_TOTAL_OUTPUT_PIXELS;
    }
}
