<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Support;

use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;

/**
 * Shared validation and decompression-bomb guard for all ImageVariantGenerator backends.
 */
final readonly class ImageInputValidator
{
    public const DEFAULT_MAX_INPUT_BYTES = 33_554_432; // 32 MiB

    public const MAX_ALLOWED_INPUT_BYTES = 134_217_728; // 128 MiB hard upper cap matching Rust MAX_ALLOWED_INPUT_BYTES

    public const DEFAULT_MAX_SOURCE_PIXELS = 40_000_000; // 40 MP

    public const DEFAULT_MAX_VARIANTS = 16;

    public const MAX_ALLOWED_VARIANTS = 64;

    public const DEFAULT_MAX_TOTAL_OUTPUT_PIXELS = 80_000_000; // 80 MP aggregate across all variants

    public const MAX_TOTAL_OUTPUT_PIXELS_LIMIT = ImageVariantGenerator::MAX_DIMENSION * ImageVariantGenerator::MAX_DIMENSION * 4;

    public int $maxInputBytes;

    public int $maxSourceWidth;

    public int $maxSourceHeight;

    public int $maxSourcePixels;

    public int $maxVariants;

    public int $maxTotalOutputPixels;

    public function __construct(
        int $maxInputBytes = self::DEFAULT_MAX_INPUT_BYTES,
        int $maxSourceWidth = ImageVariantGenerator::MAX_DIMENSION,
        int $maxSourceHeight = ImageVariantGenerator::MAX_DIMENSION,
        int $maxSourcePixels = self::DEFAULT_MAX_SOURCE_PIXELS,
        int $maxVariants = self::DEFAULT_MAX_VARIANTS,
        int $maxTotalOutputPixels = self::DEFAULT_MAX_TOTAL_OUTPUT_PIXELS,
    ) {
        if ($maxInputBytes <= 0) {
            throw new InvalidImageInputException('maxInputBytes must be a positive integer.');
        }

        if ($maxSourceWidth <= 0) {
            throw new InvalidImageInputException('maxSourceWidth must be a positive integer.');
        }

        if ($maxSourceHeight <= 0) {
            throw new InvalidImageInputException('maxSourceHeight must be a positive integer.');
        }

        if ($maxSourcePixels <= 0) {
            throw new InvalidImageInputException('maxSourcePixels must be a positive integer.');
        }

        if ($maxVariants <= 0) {
            throw new InvalidImageInputException('maxVariants must be a positive integer.');
        }

        if ($maxTotalOutputPixels <= 0) {
            throw new InvalidImageInputException('maxTotalOutputPixels must be a positive integer.');
        }

        $this->maxInputBytes = min($maxInputBytes, self::MAX_ALLOWED_INPUT_BYTES);
        $this->maxSourceWidth = min($maxSourceWidth, ImageVariantGenerator::MAX_DIMENSION);
        $this->maxSourceHeight = min($maxSourceHeight, ImageVariantGenerator::MAX_DIMENSION);
        $this->maxSourcePixels = min($maxSourcePixels, ImageVariantGenerator::MAX_DIMENSION * ImageVariantGenerator::MAX_DIMENSION);
        $this->maxVariants = min($maxVariants, self::MAX_ALLOWED_VARIANTS);
        $this->maxTotalOutputPixels = min($maxTotalOutputPixels, self::MAX_TOTAL_OUTPUT_PIXELS_LIMIT);
    }

    /**
     * Validates input payload size, target widths, WebP quality, and compression effort.
     *
     * @param  list<int>  $widths
     *
     * @throws InvalidImageInputException
     */
    public function validateParameters(string $imageBytes, array $widths, int $quality, int $effort): void
    {
        if ($imageBytes === '') {
            throw new InvalidImageInputException('Input image bytes cannot be empty.');
        }

        $byteLength = strlen($imageBytes);
        if ($byteLength > $this->maxInputBytes) {
            throw new InvalidImageInputException(sprintf(
                'Input image size (%d bytes) exceeds maximum allowed limit (%d bytes).',
                $byteLength,
                $this->maxInputBytes,
            ));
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

        if (count($widths) > $this->maxVariants) {
            throw new InvalidImageInputException(sprintf(
                'Requested %d target widths, exceeding maximum allowed variants (%d).',
                count($widths),
                $this->maxVariants,
            ));
        }

        $seen = [];
        foreach ($widths as $width) {
            if (! is_int($width)) {
                throw new InvalidImageInputException(sprintf(
                    'Target width must be an integer, got %s.',
                    get_debug_type($width),
                ));
            }

            if ($width <= 0 || $width > ImageVariantGenerator::MAX_DIMENSION) {
                throw new InvalidImageInputException(
                    sprintf('Target width %d must be between 1 and %d.', $width, ImageVariantGenerator::MAX_DIMENSION),
                );
            }

            if (isset($seen[$width])) {
                throw new InvalidImageInputException(sprintf('Duplicate target width %d.', $width));
            }

            $seen[$width] = true;
        }
    }

    /**
     * Inspects image header dimensions before decoding full pixel buffers to stop decompression bombs.
     *
     * @return array{0: int, 1: int}
     *
     * @throws InvalidImageInputException
     */
    public function validateImageHeader(string $imageBytes): array
    {
        if ($imageBytes === '') {
            throw new InvalidImageInputException('Input image bytes cannot be empty.');
        }

        $byteLength = strlen($imageBytes);
        if ($byteLength > $this->maxInputBytes) {
            throw new InvalidImageInputException(sprintf(
                'Input image size (%d bytes) exceeds maximum allowed limit (%d bytes).',
                $byteLength,
                $this->maxInputBytes,
            ));
        }

        $info = @getimagesizefromstring($imageBytes);
        if (! is_array($info) || ! isset($info[0], $info[1])) {
            throw new InvalidImageInputException('Failed to read image header: input bytes are not a supported image.');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];

        $this->validateDecodedDimensions($width, $height, 'Decoded image header reports invalid dimensions.');

        return [$width, $height];
    }

    /**
     * Validates source dimensions (both pre-decode from header and post-decode from `imagesx()`/`imagesy()`).
     *
     * @throws InvalidImageInputException
     */
    public function validateDecodedDimensions(int $width, int $height, string $invalidMessage = 'Decoded image has invalid dimensions.'): void
    {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidImageInputException($invalidMessage);
        }

        if ($width > $this->maxSourceWidth || $height > $this->maxSourceHeight) {
            throw new InvalidImageInputException(sprintf(
                'Source image dimensions %dx%d exceed configured limit %dx%d.',
                $width,
                $height,
                $this->maxSourceWidth,
                $this->maxSourceHeight,
            ));
        }

        $pixels = $width * $height;
        if ($pixels > $this->maxSourcePixels) {
            throw new InvalidImageInputException(sprintf(
                'Source image pixel count (%d) exceeds decompression-bomb limit (%d).',
                $pixels,
                $this->maxSourcePixels,
            ));
        }
    }

    /**
     * Validates a target variant's proportional height and total pixel area before allocating any canvas.
     *
     * Matches Rust `validate_target_variant()` parity: refuses variants taller than `MAX_DIMENSION`
     * and blocks upscaling memory bombs (e.g. 100x100 -> 16383x16383) exceeding `maxSourcePixels`.
     *
     * @throws InvalidImageInputException
     */
    public function validateTargetDimensions(int $sourceWidth, int $sourceHeight, int $targetWidth, int $targetHeight): void
    {
        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            throw new InvalidImageInputException('Decoded image has invalid dimensions.');
        }

        if (($sourceHeight * $targetWidth) > (ImageVariantGenerator::MAX_DIMENSION * $sourceWidth)) {
            throw new InvalidImageInputException(sprintf(
                'Variant %dpx wide would exceed maximum height %dpx.',
                $targetWidth,
                ImageVariantGenerator::MAX_DIMENSION,
            ));
        }

        $targetPixels = $targetWidth * $targetHeight;
        if ($targetPixels > $this->maxSourcePixels) {
            throw new InvalidImageInputException(sprintf(
                'Variant %dx%d has %d pixels, exceeding maximum pixel limit (%d).',
                $targetWidth,
                $targetHeight,
                $targetPixels,
                $this->maxSourcePixels,
            ));
        }
    }

    /**
     * Validates aggregate output pixel area across all requested variants before allocating/resizing any canvas.
     *
     * Matches Rust `validate_target_variants()` parity: stops multi-variant upscaling bombs (e.g. 16 variants
     * just below `maxSourcePixels` each) before allocating output buffers.
     *
     * @throws InvalidImageInputException
     */
    public function validateTotalOutputPixels(int $totalOutputPixels): void
    {
        if ($totalOutputPixels > $this->maxTotalOutputPixels) {
            throw new InvalidImageInputException(sprintf(
                'Aggregate output variants require %d pixels, exceeding aggregate output limit (%d).',
                $totalOutputPixels,
                $this->maxTotalOutputPixels,
            ));
        }
    }
}
