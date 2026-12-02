<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Php;

use GdImage;
use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Data\ImageVariant;
use Olgun\RustBridge\Data\ImageVariantBatch;
use Olgun\RustBridge\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Exceptions\RustBridgeException;

final class GdImageVariantGenerator implements ImageVariantGenerator
{
    public function generateWebpVariants(
        string $imageBytes,
        array $widths = self::DEFAULT_WIDTHS,
        int $quality = self::DEFAULT_QUALITY,
        int $effort = self::DEFAULT_EFFORT,
    ): ImageVariantBatch {
        $this->assertGdWebpSupport();
        $this->validateInputs($imageBytes, $widths, $quality, $effort);

        // Decode input bytes once and reuse the source GdImage across every target width.
        $source = @imagecreatefromstring($imageBytes);
        if (! $source instanceof GdImage) {
            throw new InvalidImageInputException('Failed to decode input image bytes with PHP GD.');
        }

        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }
        imagealphablending($source, true);
        imagesavealpha($source, true);

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);

        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            throw new InvalidImageInputException('Decoded image has invalid dimensions.');
        }

        $variants = [];

        foreach ($widths as $targetWidth) {
            $targetHeight = $this->proportionalHeight($sourceWidth, $sourceHeight, $targetWidth);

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
        ob_start();
        $ok = imagewebp($image, null, $quality);
        $bytes = ob_get_clean();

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

    /**
     * @param  list<int>  $widths
     */
    private function validateInputs(string $imageBytes, array $widths, int $quality, int $effort): void
    {
        if ($imageBytes === '') {
            throw new InvalidImageInputException('Input image bytes cannot be empty.');
        }

        if ($quality < 1 || $quality > 100) {
            throw new InvalidImageInputException(
                sprintf('Invalid WebP quality %d: expected an integer between 1 and 100.', $quality),
            );
        }

        if ($effort < 0 || $effort > 6) {
            throw new InvalidImageInputException(
                sprintf('Invalid WebP effort %d: expected an integer between 0 and 6.', $effort),
            );
        }

        if ($widths === []) {
            throw new InvalidImageInputException('At least one target width is required.');
        }

        $seen = [];
        foreach ($widths as $width) {
            if ($width <= 0 || $width > self::MAX_DIMENSION) {
                throw new InvalidImageInputException(
                    sprintf('Target width %d must be between 1 and %d.', $width, self::MAX_DIMENSION),
                );
            }

            if (isset($seen[$width])) {
                throw new InvalidImageInputException(sprintf('Duplicate target width %d.', $width));
            }

            $seen[$width] = true;
        }
    }
}
