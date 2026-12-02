<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Native;

use Olgun\RustBridge\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Data\ImageVariant;
use Olgun\RustBridge\Data\ImageVariantBatch;
use Olgun\RustBridge\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Throwable;

final class NativeImageVariantGenerator implements ImageVariantGenerator
{
    public function __construct(
        private readonly NativeExtensionDetector $detector,
    ) {}

    public function generateWebpVariants(
        string $imageBytes,
        array $widths = self::DEFAULT_WIDTHS,
        int $quality = self::DEFAULT_QUALITY,
        int $effort = self::DEFAULT_EFFORT,
    ): ImageVariantBatch {
        $status = $this->detector->assertCompatible();

        if ($imageBytes === '') {
            throw new InvalidImageInputException('Input image bytes cannot be empty.');
        }

        try {
            /** @var array{source_width: int, source_height: int, variants: array<int, array{width: int, height: int, bytes: string, size_bytes: int}>} $raw */
            $raw = \laravel_rust_bridge_generate_webp_variants($imageBytes, array_values($widths), $quality, $effort);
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
}
