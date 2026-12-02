<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Data;

final readonly class ImageVariant
{
    public function __construct(
        public int $width,
        public int $height,
        public string $bytes,
        public int $sizeBytes,
        public string $mimeType = 'image/webp',
    ) {}
}
