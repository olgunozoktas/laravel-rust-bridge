<?php

declare(strict_types=1);

/*
 * Calls the image-variants extension functions directly, so each argument and return type crosses the
 * ext-php-rs boundary without the PHP adapter in between: a binary string, a list of ints, optional
 * ints, an optional array, a nested array return value and a thrown exception.
 */

beforeEach(function (): void {
    if (! extension_loaded('laravel_rust_image_variants')) {
        $this->markTestSkipped('Run with `-d extension=target/release/liblaravel_rust_image_variants.{so,dylib}` to execute native extension tests.');
    }
});

it('returns the crate version as a string and the ABI version as an int', function (): void {
    expect(laravel_rust_image_variants_version())->toBe('0.11.0')
        ->and(laravel_rust_image_variants_abi_version())->toBe(1);
});

it('returns a nested array keyed by width with int fields and WebP bytes', function (): void {
    $result = laravel_rust_image_variants_generate_webp_variants($this->syntheticPng(400, 200), [100, 200], 80);

    expect($result['source_width'])->toBe(400)
        ->and($result['source_height'])->toBe(200)
        ->and(array_keys($result['variants']))->toBe([100, 200]);

    foreach ([100 => 50, 200 => 100] as $width => $height) {
        $variant = $result['variants'][$width];
        expect($variant['width'])->toBe($width)
            ->and($variant['height'])->toBe($height)
            ->and($variant['size_bytes'])->toBe(strlen($variant['bytes']))
            ->and(substr($variant['bytes'], 0, 4))->toBe('RIFF')
            ->and(substr($variant['bytes'], 8, 4))->toBe('WEBP');
    }
});

it('accepts null and an int for the optional effort argument', function (): void {
    $png = $this->syntheticPng(300, 150);

    $withNull = laravel_rust_image_variants_generate_webp_variants($png, [150], 80, null, null);
    $withEffort = laravel_rust_image_variants_generate_webp_variants($png, [150], 80, 0);

    expect($withNull['variants'][150]['height'])->toBe(75)
        ->and($withEffort['variants'][150]['height'])->toBe(75);

    expect(fn () => laravel_rust_image_variants_generate_webp_variants($png, [150], 80, 7))
        ->toThrow(Exception::class, 'INVALID_INPUT: invalid WebP effort 7: expected an integer between 0 and 6');
});

it('reads the limits array and applies its values', function (): void {
    $png = $this->syntheticPng(300, 150);

    expect(fn () => laravel_rust_image_variants_generate_webp_variants($png, [100, 150], 80, null, ['max_variants' => 1]))
        ->toThrow(Exception::class, 'INVALID_INPUT: ')
        ->and(fn () => laravel_rust_image_variants_generate_webp_variants($png, [100], 80, null, ['max_source_width' => 299]))
        ->toThrow(Exception::class, 'INVALID_INPUT: ')
        ->and(fn () => laravel_rust_image_variants_generate_webp_variants($png, [100], 80, null, ['max_input_bytes' => 'big']))
        ->toThrow(Exception::class, 'INVALID_INPUT: limit `max_input_bytes` must be a positive integer');

    $allowed = laravel_rust_image_variants_generate_webp_variants($png, [100], 80, null, ['max_variants' => 1, 'max_source_width' => 300]);
    expect(array_keys($allowed['variants']))->toBe([100]);
});

it('throws a PHP exception with the error text for a bad width or quality', function (): void {
    $png = $this->syntheticPng(300, 150);

    expect(fn () => laravel_rust_image_variants_generate_webp_variants($png, [0], 80))
        ->toThrow(Exception::class, 'INVALID_INPUT: width 0 must be a positive 32-bit integer')
        ->and(fn () => laravel_rust_image_variants_generate_webp_variants($png, [100], 101))
        ->toThrow(Exception::class, 'INVALID_INPUT: invalid WebP quality 101: expected an integer between 1 and 100');
});
