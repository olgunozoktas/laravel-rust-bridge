<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\Jobs\GenerateScreenshotVariantsJob;

it('generates three WebP variants (768, 960, 1536) in one call via PHP GD fallback', function (): void {
    config()->set('rust_bridge.native.backend', 'php');

    /** @var ImageVariantGenerator $generator */
    $generator = $this->app->make(ImageVariantGenerator::class);
    $batch = $generator->generateWebpVariants($this->syntheticPng(1920, 1080));

    expect($batch->backend)->toBe('php-gd')
        ->and($batch->sourceWidth)->toBe(1920)
        ->and($batch->sourceHeight)->toBe(1080)
        ->and($batch->widths())->toBe([768, 960, 1536]);

    foreach ([768 => 432, 960 => 540, 1536 => 864] as $width => $expectedHeight) {
        $variant = $batch->variant($width);
        expect($variant)->not->toBeNull()
            ->and($variant->width)->toBe($width)
            ->and($variant->height)->toBe($expectedHeight)
            ->and($variant->mimeType)->toBe('image/webp')
            ->and(substr($variant->bytes, 0, 4))->toBe('RIFF')
            ->and(substr($variant->bytes, 8, 4))->toBe('WEBP')
            ->and($variant->sizeBytes)->toBe(strlen($variant->bytes));

        $info = getimagesizefromstring($variant->bytes);
        expect($info)->not->toBeFalse()
            ->and($info[0])->toBe($width)
            ->and($info[1])->toBe($expectedHeight)
            ->and($info['mime'])->toBe('image/webp');
    }
});

it('rejects invalid screenshot input bytes, widths, and quality via PHP GD', function (): void {
    config()->set('rust_bridge.native.backend', 'php');

    /** @var ImageVariantGenerator $generator */
    $generator = $this->app->make(ImageVariantGenerator::class);
    $validPng = $this->syntheticPng(320, 180);

    expect(fn () => $generator->generateWebpVariants(''))->toThrow(InvalidImageInputException::class)
        ->and(fn () => $generator->generateWebpVariants('corrupt-bytes'))->toThrow(InvalidImageInputException::class)
        ->and(fn () => $generator->generateWebpVariants($validPng, []))->toThrow(InvalidImageInputException::class)
        ->and(fn () => $generator->generateWebpVariants($validPng, [0, 768]))->toThrow(InvalidImageInputException::class)
        ->and(fn () => $generator->generateWebpVariants($validPng, [768, 768]))->toThrow(InvalidImageInputException::class)
        ->and(fn () => $generator->generateWebpVariants($validPng, [768], 0))->toThrow(InvalidImageInputException::class)
        ->and(fn () => $generator->generateWebpVariants($validPng, [768], 101))->toThrow(InvalidImageInputException::class);
});

it('generates identical dimensions via native ext-php-rs extension when loaded', function (): void {
    if (! extension_loaded(ImageVariantsServiceProvider::EXTENSION_NAME)) {
        $this->markTestSkipped('Run with `-d extension=target/release/liblaravel_rust_image_variants.{so,dylib}` to execute native extension tests.');
    }

    config()->set('rust_bridge.native.backend', 'native');

    /** @var ImageVariantGenerator $generator */
    $generator = $this->app->make(ImageVariantGenerator::class);
    $batch = $generator->generateWebpVariants($this->syntheticPng(1920, 1080));

    expect($batch->backend)->toBe('native')
        ->and($batch->extensionVersion)->toBe('0.17.0')
        ->and($batch->sourceWidth)->toBe(1920)
        ->and($batch->sourceHeight)->toBe(1080)
        ->and($batch->widths())->toBe([768, 960, 1536]);

    foreach ([768 => 432, 960 => 540, 1536 => 864] as $width => $expectedHeight) {
        $variant = $batch->variant($width);
        expect($variant)->not->toBeNull()
            ->and($variant->width)->toBe($width)
            ->and($variant->height)->toBe($expectedHeight)
            ->and(substr($variant->bytes, 0, 4))->toBe('RIFF')
            ->and(substr($variant->bytes, 8, 4))->toBe('WEBP');

        $info = getimagesizefromstring($variant->bytes);
        expect($info)->not->toBeFalse()
            ->and($info[0])->toBe($width)
            ->and($info[1])->toBe($expectedHeight)
            ->and($info['mime'])->toBe('image/webp');
    }

    expect(fn () => $generator->generateWebpVariants('corrupt-bytes'))
        ->toThrow(InvalidImageInputException::class);
});

it('executes the Horizon-compatible GenerateScreenshotVariantsJob via DI', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('captures/home.png', $this->syntheticPng(1920, 1080));

    $job = new GenerateScreenshotVariantsJob(
        sourcePath: 'captures/home.png',
        outputDirectory: 'variants/home',
        disk: 'local',
        screenshotId: 'shot-42',
    );

    expect($job->tags())->toBe(['screenshots', 'webp-variants', 'screenshot:shot-42']);

    dispatch_sync($job);

    foreach ([768, 960, 1536] as $width) {
        $path = "variants/home/variant-{$width}.webp";
        expect(Storage::disk('local')->exists($path))->toBeTrue();
        $bytes = (string) Storage::disk('local')->get($path);
        $info = getimagesizefromstring($bytes);
        expect($info)->not->toBeFalse()
            ->and($info[0])->toBe($width)
            ->and($info['mime'])->toBe('image/webp');
    }
});
