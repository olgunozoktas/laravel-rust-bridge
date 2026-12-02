<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Data;

final readonly class ImageVariantBatch
{
    /**
     * @param  array<int, ImageVariant>  $variants
     */
    public function __construct(
        public int $sourceWidth,
        public int $sourceHeight,
        public array $variants,
        public string $backend,
        public ?string $extensionVersion = null,
    ) {}

    public function variant(int $width): ?ImageVariant
    {
        return $this->variants[$width] ?? null;
    }

    /**
     * @return list<int>
     */
    public function widths(): array
    {
        return array_keys($this->variants);
    }
}
