<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Examples\ImageVariants\Jobs;

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;

/**
 * Existing-style Laravel Horizon job that generates three WebP variants (768, 960, 1536)
 * from a screenshot in a single call to the container-resolved ImageVariantGenerator.
 */
class GenerateScreenshotVariantsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 15, 60];

    public int $timeout = 60;

    /**
     * @param  list<int>  $widths
     */
    public function __construct(
        public readonly string $sourcePath,
        public readonly string $outputDirectory,
        public readonly string $disk = 'local',
        public readonly array $widths = ImageVariantGenerator::DEFAULT_WIDTHS,
        public readonly int $quality = ImageVariantGenerator::DEFAULT_QUALITY,
        public readonly ?string $screenshotId = null,
        public readonly int $effort = ImageVariantGenerator::DEFAULT_EFFORT,
    ) {
        self::assertSafeRelativePath($this->sourcePath, 'sourcePath');
        self::assertSafeRelativePath($this->outputDirectory, 'outputDirectory', allowEmpty: true);
    }

    /**
     * Horizon dashboard tags for filtering and metrics.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        $tags = ['screenshots', 'webp-variants'];

        if ($this->screenshotId !== null && $this->screenshotId !== '') {
            $tags[] = 'screenshot:'.$this->screenshotId;
        }

        return $tags;
    }

    public function handle(
        ImageVariantGenerator $variants,
        FilesystemFactory $filesystems,
        ?ImageInputValidator $validator = null,
    ): void {
        // Re-validate paths on execution to defend against tampered deserialized queue payloads.
        self::assertSafeRelativePath($this->sourcePath, 'sourcePath');
        self::assertSafeRelativePath($this->outputDirectory, 'outputDirectory', allowEmpty: true);

        $maxInputBytes = ($validator ?? new ImageInputValidator)->maxInputBytes;
        $storage = $filesystems->disk($this->disk);

        if (! $storage->exists($this->sourcePath)) {
            throw new InvalidImageInputException(
                sprintf('Screenshot "%s" was not found on disk "%s".', $this->sourcePath, $this->disk),
            );
        }

        $size = $storage->size($this->sourcePath);
        if ($size <= 0) {
            throw new InvalidImageInputException(
                sprintf('Screenshot "%s" on disk "%s" is empty.', $this->sourcePath, $this->disk),
            );
        }

        if ($size > $maxInputBytes) {
            throw new InvalidImageInputException(sprintf(
                'Screenshot "%s" on disk "%s" (%d bytes) exceeds maximum allowed limit (%d bytes).',
                $this->sourcePath,
                $this->disk,
                $size,
                $maxInputBytes,
            ));
        }

        $bytes = null;
        if (method_exists($storage, 'readStream')) {
            $stream = $storage->readStream($this->sourcePath);
            if (is_resource($stream)) {
                try {
                    $read = stream_get_contents($stream, $maxInputBytes + 1);
                    $bytes = is_string($read) ? $read : null;
                } finally {
                    if (is_resource($stream)) {
                        @fclose($stream);
                    }
                }
            }
        }

        if ($bytes === null) {
            // Fallback only if a test fake or custom adapter does not provide a stream resource.
            $fallback = $storage->get($this->sourcePath);
            $bytes = is_string($fallback) ? $fallback : null;
        }

        if (! is_string($bytes) || $bytes === '') {
            throw new InvalidImageInputException(
                sprintf('Screenshot "%s" on disk "%s" is empty.', $this->sourcePath, $this->disk),
            );
        }

        if (strlen($bytes) > $maxInputBytes) {
            throw new InvalidImageInputException(sprintf(
                'Screenshot "%s" on disk "%s" exceeds maximum allowed limit (%d bytes).',
                $this->sourcePath,
                $this->disk,
                $maxInputBytes,
            ));
        }

        $batch = $variants->generateWebpVariants(
            imageBytes: $bytes,
            widths: $this->widths,
            quality: $this->quality,
            effort: $this->effort,
        );

        $prefix = trim($this->outputDirectory, '/');

        foreach ($batch->variants as $variant) {
            $targetPath = $prefix === ''
                ? sprintf('variant-%d.webp', $variant->width)
                : sprintf('%s/variant-%d.webp', $prefix, $variant->width);

            $storage->put($targetPath, $variant->bytes);
        }
    }

    private static function assertSafeRelativePath(string $path, string $field, bool $allowEmpty = false): void
    {
        if (! $allowEmpty && trim($path) === '') {
            throw new InvalidImageInputException(sprintf('%s cannot be empty.', $field));
        }

        if (str_starts_with($path, '/')) {
            throw new InvalidImageInputException(sprintf('%s must be a relative path without a leading "/".', $field));
        }

        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            throw new InvalidImageInputException(sprintf('%s contains invalid path characters.', $field));
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                throw new InvalidImageInputException(
                    sprintf('%s cannot contain parent directory traversal ("..").', $field),
                );
            }
        }
    }
}
