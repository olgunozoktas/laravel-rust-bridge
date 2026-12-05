<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;

it('refuses each invalid image parameter with its own reason', function (string $bytes, array $widths, int $quality, int $effort, string $reason): void {
    $validator = new ImageInputValidator(maxInputBytes: 100, maxVariants: 3);

    expect(fn () => $validator->validateParameters($bytes, $widths, $quality, $effort))
        ->toThrow(InvalidImageInputException::class, $reason);
})->with([
    'empty input' => ['', [10], 80, 4, 'Input image bytes cannot be empty.'],
    'input over the byte limit' => [str_repeat('x', 101), [10], 80, 4, 'Input image size (101 bytes) exceeds maximum allowed limit (100 bytes).'],
    'quality 0' => ['x', [10], 0, 4, 'Invalid WebP quality 0: expected an integer between 1 and 100.'],
    'quality 101' => ['x', [10], 101, 4, 'Invalid WebP quality 101'],
    'effort -1' => ['x', [10], 80, -1, 'Invalid WebP effort -1: expected an integer between 0 and 6.'],
    'effort 7' => ['x', [10], 80, 7, 'Invalid WebP effort 7'],
    'no widths' => ['x', [], 80, 4, 'At least one target width is required.'],
    'too many widths' => ['x', [1, 2, 3, 4], 80, 4, 'Requested 4 target widths, exceeding maximum allowed variants (3).'],
    'width 0' => ['x', [0], 80, 4, 'Target width 0 must be between 1 and 16383.'],
    'width over the maximum' => ['x', [ImageVariantGenerator::MAX_DIMENSION + 1], 80, 4, 'Target width 16384 must be between 1 and 16383.'],
    'duplicate width' => ['x', [10, 20, 10], 80, 4, 'Duplicate target width 10.'],
]);

it('accepts the limits of each image parameter', function (): void {
    $validator = new ImageInputValidator(maxInputBytes: 100, maxVariants: 3);

    $validator->validateParameters(str_repeat('x', 100), [1, ImageVariantGenerator::MAX_DIMENSION, 500], 1, 0);
    $validator->validateParameters('x', [10], 100, 6);

    expect(true)->toBeTrue();
});

it('uses 32 MiB, 40 MP and 16 variants as the default limits', function (): void {
    $validator = new ImageInputValidator;

    expect($validator->maxInputBytes)->toBe(32 * 1024 * 1024)
        ->and($validator->maxSourcePixels)->toBe(40_000_000)
        ->and($validator->maxVariants)->toBe(16)
        ->and($validator->maxSourceWidth)->toBe(ImageVariantGenerator::MAX_DIMENSION)
        ->and($validator->maxSourceHeight)->toBe(ImageVariantGenerator::MAX_DIMENSION);
});

it('reads the dimensions from the image header', function (): void {
    expect((new ImageInputValidator)->validateImageHeader($this->syntheticPng(64, 32)))->toBe([64, 32]);
});

it('refuses bytes that are not an image', function (): void {
    expect(fn () => (new ImageInputValidator)->validateImageHeader('definitely not an image'))
        ->toThrow(InvalidImageInputException::class, 'Failed to read image header: input bytes are not a supported image.');
});

it('refuses a source image over the width or height limit before it decodes pixels', function (): void {
    $png = $this->syntheticPng(64, 32);

    expect(fn () => (new ImageInputValidator(maxSourceWidth: 63))->validateImageHeader($png))
        ->toThrow(InvalidImageInputException::class, 'Source image dimensions 64x32 exceed configured limit 63x16383.')
        ->and(fn () => (new ImageInputValidator(maxSourceHeight: 31))->validateImageHeader($png))
        ->toThrow(InvalidImageInputException::class, 'Source image dimensions 64x32 exceed configured limit 16383x31.');
});

it('refuses a source image over the pixel limit', function (): void {
    $png = $this->syntheticPng(64, 32);

    expect((new ImageInputValidator(maxSourcePixels: 2048))->validateImageHeader($png))->toBe([64, 32])
        ->and(fn () => (new ImageInputValidator(maxSourcePixels: 2047))->validateImageHeader($png))
        ->toThrow(InvalidImageInputException::class, 'Source image pixel count (2048) exceeds decompression-bomb limit (2047).');
});
