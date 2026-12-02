<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Contracts;

use Olgun\RustBridge\Examples\ImageVariants\Data\ImageVariantBatch;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Exceptions\NativeExtensionException;

interface ImageVariantGenerator
{
    /** @var list<int> */
    public const array DEFAULT_WIDTHS = [768, 960, 1536];

    public const int DEFAULT_QUALITY = 80;

    /** Default libwebp compression effort (method 4 matches PHP GD's fixed default). */
    public const int DEFAULT_EFFORT = 4;

    public const int MAX_DIMENSION = 16384;

    /**
     * Decodes the input screenshot once and produces WebP variants for every width in one call.
     *
     * @param  list<int>  $widths
     * @param  int  $effort  libwebp compression effort (0 = fastest, 4 = default parity with PHP GD, 6 = slowest/smallest).
     *                       The PHP GD fallback validates the range but always encodes at GD's fixed default effort (4).
     *
     * @throws InvalidImageInputException
     * @throws NativeExtensionException
     */
    public function generateWebpVariants(
        string $imageBytes,
        array $widths = self::DEFAULT_WIDTHS,
        int $quality = self::DEFAULT_QUALITY,
        int $effort = self::DEFAULT_EFFORT,
    ): ImageVariantBatch;

    public function backendName(): string;
}
