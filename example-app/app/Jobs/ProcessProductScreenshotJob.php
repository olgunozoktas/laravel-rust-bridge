<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;

/**
 * Example application Horizon job demonstrating dependency injection of ImageVariantGenerator.
 */
final class ProcessProductScreenshotJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 90];

    public int $timeout = 60;

    public function __construct(
        public readonly string $productId,
        public readonly string $sourcePath,
        public readonly string $outputPrefix,
        public readonly string $disk = 'local',
    ) {}

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['horizon:screenshots', 'product:'.$this->productId];
    }

    public function handle(ImageVariantGenerator $variants, FilesystemFactory $filesystems): void
    {
        $disk = $filesystems->disk($this->disk);
        $rawBytes = (string) $disk->get($this->sourcePath);

        $batch = $variants->generateWebpVariants($rawBytes);

        foreach ($batch->variants as $variant) {
            $disk->put(
                sprintf('%s/%s-%d.webp', trim($this->outputPrefix, '/'), $this->productId, $variant->width),
                $variant->bytes,
            );
        }
    }
}
