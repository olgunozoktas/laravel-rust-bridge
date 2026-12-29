<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Php;

use GdImage;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Data\ImageVariant;
use Olgun\RustBridge\Examples\ImageVariants\Data\ImageVariantBatch;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Exceptions\RustBridgeException;

final class GdImageVariantGenerator implements ImageVariantGenerator
{
    private readonly ImageInputValidator $validator;

    public function __construct(?ImageInputValidator $validator = null)
    {
        $this->validator = $validator ?? new ImageInputValidator;
    }

    public function generateWebpVariants(
        string $imageBytes,
        array $widths = self::DEFAULT_WIDTHS,
        int $quality = self::DEFAULT_QUALITY,
        int $effort = self::DEFAULT_EFFORT,
    ): ImageVariantBatch {
        $this->assertGdWebpSupport();
        $this->validator->validateParameters($imageBytes, $widths, $quality, $effort);
        // Check header dimensions and target/aggregate output budgets BEFORE GD allocates a full pixel bitmap.
        [$headerWidth, $headerHeight] = $this->validator->validateImageHeader($imageBytes);
        $this->validateTargetVariants($headerWidth, $headerHeight, $widths);

        // Decode input bytes once and reuse the source GdImage across every target width.
        $source = @imagecreatefromstring($imageBytes);
        if (! $source instanceof GdImage) {
            throw new InvalidImageInputException('Failed to decode input image bytes with PHP GD.');
        }

        if (! imageistruecolor($source) && ! imagepalettetotruecolor($source)) {
            throw new RustBridgeException('PHP GD failed to convert palette image to truecolor.');
        }
        imagealphablending($source, true);
        imagesavealpha($source, true);

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);

        // Re-check decoded dimensions and target budgets post-decode in case header metadata disagreed with GD's bitmap.
        $this->validator->validateDecodedDimensions($sourceWidth, $sourceHeight);
        $targetHeights = $this->validateTargetVariants($sourceWidth, $sourceHeight, $widths);

        $variants = [];

        foreach ($widths as $targetWidth) {
            $targetHeight = $targetHeights[$targetWidth];

            if ($targetWidth === $sourceWidth && $targetHeight === $sourceHeight) {
                $webpBytes = $this->encodeWebp($source, $quality, $targetWidth, $targetHeight);
            } else {
                $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
                if (! $canvas instanceof GdImage) {
                    throw new RustBridgeException(
                        sprintf('Failed to allocate GD canvas for %dx%d.', $targetWidth, $targetHeight),
                    );
                }

                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);

                $resampled = imagecopyresampled(
                    $canvas,
                    $source,
                    0,
                    0,
                    0,
                    0,
                    $targetWidth,
                    $targetHeight,
                    $sourceWidth,
                    $sourceHeight,
                );

                if (! $resampled) {
                    throw new RustBridgeException(
                        sprintf('Failed to resample image to %dx%d.', $targetWidth, $targetHeight),
                    );
                }

                $webpBytes = $this->encodeWebp($canvas, $quality, $targetWidth, $targetHeight);
                unset($canvas);
            }

            $variants[$targetWidth] = new ImageVariant(
                width: $targetWidth,
                height: $targetHeight,
                bytes: $webpBytes,
                sizeBytes: strlen($webpBytes),
            );
        }

        unset($source);

        return new ImageVariantBatch(
            sourceWidth: $sourceWidth,
            sourceHeight: $sourceHeight,
            variants: $variants,
            backend: $this->backendName(),
            extensionVersion: null,
        );
    }

    public function backendName(): string
    {
        return 'php-gd';
    }

    /**
     * Validates every target variant's proportional height and aggregate output pixels.
     *
     * @param  list<int>  $widths
     * @return array<int, int>
     */
    private function validateTargetVariants(int $sourceWidth, int $sourceHeight, array $widths): array
    {
        $targetHeights = [];
        $totalOutputPixels = 0;

        foreach ($widths as $targetWidth) {
            $targetHeight = $this->proportionalHeight($sourceWidth, $sourceHeight, $targetWidth);
            $this->validator->validateTargetDimensions($sourceWidth, $sourceHeight, $targetWidth, $targetHeight);
            $totalOutputPixels += $targetWidth * $targetHeight;
            $this->validator->validateTotalOutputPixels($totalOutputPixels);
            $targetHeights[$targetWidth] = $targetHeight;
        }

        return $targetHeights;
    }

    private function proportionalHeight(int $sourceWidth, int $sourceHeight, int $targetWidth): int
    {
        if ($targetWidth === $sourceWidth) {
            return $sourceHeight;
        }

        $scaled = (int) max(1, round(($sourceHeight * $targetWidth) / $sourceWidth));

        return min($scaled, self::MAX_DIMENSION);
    }

    private function encodeWebp(GdImage $image, int $quality, int $width, int $height): string
    {
        $levelBefore = ob_get_level();
        ob_start();
        $ok = false;
        $bytes = false;

        try {
            $ok = imagewebp($image, null, $quality);
            $bytes = ob_get_clean();
        } finally {
            while (ob_get_level() > $levelBefore) {
                ob_end_clean();
            }
        }

        if (! $ok || ! is_string($bytes) || strlen($bytes) < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            throw new RustBridgeException(
                sprintf('PHP GD failed to encode %dx%d WebP variant.', $width, $height),
            );
        }

        return $bytes;
    }

    private function assertGdWebpSupport(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            throw new RustBridgeException(
                'The PHP GD extension with WebP support is required for the pure PHP fallback backend.',
            );
        }

        $info = gd_info();
        if (($info['WebP Support'] ?? false) !== true) {
            throw new RustBridgeException(
                'PHP GD is loaded, but it was compiled without WebP support.',
            );
        }
    }
}
