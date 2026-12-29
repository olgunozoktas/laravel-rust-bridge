//! Unit tests of `ImageLimits` and of the request checks that run before any pixel is decoded.

use super::*;
use crate::{generate_webp_variants_with_limits, proportional_height};

fn limit_message(result: Result<(), ImageVariantError>) -> String {
    match result {
        Err(ImageVariantError::LimitExceeded(message)) => message,
        other => panic!("expected LimitExceeded, got {other:?}"),
    }
}

#[test]
fn defaults_are_32_mib_the_libwebp_side_40_megapixels_and_16_variants() {
    let limits = ImageLimits::default();
    assert_eq!(limits.max_input_bytes, 32 * 1024 * 1024);
    assert_eq!(limits.max_source_width, MAX_DIMENSION);
    assert_eq!(limits.max_source_height, MAX_DIMENSION);
    assert_eq!(limits.max_source_pixels, 40_000_000);
    assert_eq!(limits.max_variants, 16);
}

#[test]
fn request_check_refuses_too_many_bytes_or_variants_at_the_limit_plus_one() {
    let limits = ImageLimits {
        max_input_bytes: 10,
        max_variants: 2,
        ..ImageLimits::default()
    };

    assert!(limits.check_request(&[0; 10], &[1, 2]).is_ok());
    assert_eq!(
        limit_message(limits.check_request(&[0; 11], &[1])),
        "input size 11 bytes exceeds maximum 10 bytes"
    );
    assert_eq!(
        limit_message(limits.check_request(&[0; 1], &[1, 2, 3])),
        "requested 3 variants exceeds maximum 2"
    );
}

#[test]
fn dimension_check_refuses_zero_sides_each_side_limit_and_the_pixel_limit() {
    let limits = ImageLimits {
        max_source_width: 100,
        max_source_height: 50,
        max_source_pixels: 4_000,
        ..ImageLimits::default()
    };

    assert!(matches!(
        limits.check_dimensions(0, 10),
        Err(ImageVariantError::Decode(_))
    ));
    assert!(matches!(
        limits.check_dimensions(10, 0),
        Err(ImageVariantError::Decode(_))
    ));
    assert_eq!(
        limit_message(limits.check_dimensions(101, 1)),
        "source dimensions 101x1 exceed limit 100x50"
    );
    assert_eq!(
        limit_message(limits.check_dimensions(1, 51)),
        "source dimensions 1x51 exceed limit 100x50"
    );
    assert!(limits.check_dimensions(80, 50).is_ok());
    assert_eq!(
        limit_message(limits.check_dimensions(81, 50)),
        "source image has 4050 pixels, exceeding decompression-bomb limit 4000"
    );
}

#[test]
fn pixel_count_cannot_overflow_with_the_largest_sides() {
    let limits = ImageLimits {
        max_source_width: u32::MAX,
        max_source_height: u32::MAX,
        max_source_pixels: u64::MAX - 1,
        ..ImageLimits::default()
    };

    // Extreme limits clamp consistently to MAX_DIMENSION and MAX_SOURCE_PIXELS_LIMIT without overflow.
    assert!(
        limits
            .check_dimensions(MAX_DIMENSION, MAX_DIMENSION)
            .is_ok()
    );
    assert!(matches!(
        limits.check_dimensions(u32::MAX, u32::MAX),
        Err(ImageVariantError::LimitExceeded(_))
    ));
}

#[test]
fn decode_budget_is_four_bytes_a_pixel_plus_32_mib_and_saturates() {
    let limits = ImageLimits {
        max_source_pixels: 1_000,
        ..ImageLimits::default()
    };
    let budget = 4_000 + 32 * 1024 * 1024;
    assert_eq!(limits.max_alloc_bytes(), budget);
    assert!(limits.check_decode_budget(budget - 1, 1).is_ok());
    assert_eq!(
        limit_message(limits.check_decode_budget(budget, 1)),
        format!(
            "decoding needs {} bytes, exceeding the allocation limit {budget} bytes",
            budget + 1
        )
    );
    assert!(limits.check_decode_budget(u64::MAX, u64::MAX).is_err());

    let huge = ImageLimits {
        max_source_pixels: u64::MAX,
        ..ImageLimits::default()
    };
    assert_eq!(clamp_source_pixels_limit(0), 1);
    assert_eq!(clamp_source_pixels_limit(40_000_000), 40_000_000);
    assert_eq!(clamp_source_pixels_limit(u64::MAX), MAX_SOURCE_PIXELS_LIMIT);
    assert_eq!(
        huge.max_alloc_bytes(),
        MAX_SOURCE_PIXELS_LIMIT * 4 + 32 * 1024 * 1024
    );
}

#[test]
fn codec_limits_copy_the_side_limits_and_the_allocation_budget() {
    let limits = ImageLimits {
        max_source_width: 640,
        max_source_height: 480,
        max_source_pixels: 10,
        ..ImageLimits::default()
    };
    let codec = limits.to_codec_limits();
    assert_eq!(codec.max_image_width, Some(640));
    assert_eq!(codec.max_image_height, Some(480));
    assert_eq!(codec.max_alloc, Some(limits.max_alloc_bytes()));
}

#[test]
fn every_request_refusal_happens_before_the_bytes_are_decoded() {
    // The input is not an image: a refusal with any other reason than Decode proves that no decode ran.
    let junk = b"not an image at all";
    let limits = ImageLimits::default();
    let refuse = |bytes: &[u8], widths: &[u32], quality: u8, effort: u8| {
        generate_webp_variants_with_limits(bytes, widths, quality, effort, limits)
            .expect_err("the request must be refused")
    };

    assert!(matches!(
        refuse(junk, &[10], 0, 4),
        ImageVariantError::InvalidQuality(0)
    ));
    assert!(matches!(
        refuse(junk, &[10], 101, 4),
        ImageVariantError::InvalidQuality(101)
    ));
    assert!(matches!(
        refuse(junk, &[10], 80, 7),
        ImageVariantError::InvalidEffort(7)
    ));
    assert_eq!(
        refuse(junk, &[], 80, 4).to_string(),
        "invalid target widths: at least one target width is required"
    );
    assert_eq!(
        refuse(junk, &[0], 80, 4).to_string(),
        "invalid target widths: width 0 must be between 1 and 16383"
    );
    assert_eq!(
        refuse(junk, &[MAX_DIMENSION + 1], 80, 4).to_string(),
        "invalid target widths: width 16384 must be between 1 and 16383"
    );
    assert_eq!(
        refuse(junk, &[10, 20, 10], 80, 4).to_string(),
        "invalid target widths: duplicate target width 10"
    );
    assert!(matches!(
        refuse(junk, &[1; 17], 80, 4),
        ImageVariantError::LimitExceeded(_)
    ));
    assert!(matches!(
        refuse(junk, &[10], 80, 4),
        ImageVariantError::Decode(_)
    ));
}

#[test]
fn proportional_height_rounds_like_the_php_fallback_and_stays_in_range() {
    assert_eq!(proportional_height(1920, 1080, 1920), 1080);
    assert_eq!(proportional_height(1920, 1080, 768), 432);
    assert_eq!(proportional_height(3, 2, 2), 1); // 1.33 rounds down
    assert_eq!(proportional_height(4, 3, 2), 2); // 1.5 rounds half away from zero
    assert_eq!(proportional_height(10_000, 1, 1), 1); // never 0
    assert_eq!(proportional_height(1, 100, 16_383), MAX_DIMENSION); // capped
}

#[test]
fn v0100_max_variants_and_total_output_pixels_are_upper_clamped_and_reject_upscaling_bombs() {
    let defaults = ImageLimits::default();
    assert_eq!(defaults.max_total_output_pixels, 80_000_000);
    assert_eq!(clamp_max_variants_limit(0), 1);
    assert_eq!(clamp_max_variants_limit(16), 16);
    assert_eq!(clamp_max_variants_limit(usize::MAX), MAX_ALLOWED_VARIANTS);

    assert_eq!(clamp_total_output_pixels_limit(0), 1);
    assert_eq!(clamp_total_output_pixels_limit(80_000_000), 80_000_000);
    assert_eq!(
        clamp_total_output_pixels_limit(u64::MAX),
        MAX_TOTAL_OUTPUT_PIXELS_LIMIT
    );

    // Even when a caller configures max_variants = usize::MAX, > MAX_ALLOWED_VARIANTS is rejected.
    let unclamped = ImageLimits {
        max_variants: usize::MAX,
        ..ImageLimits::default()
    };
    let too_many: Vec<u32> = (1..=(MAX_ALLOWED_VARIANTS as u32 + 1)).collect();
    assert!(matches!(
        unclamped.check_request(b"x", &too_many),
        Err(ImageVariantError::LimitExceeded(ref m)) if m.contains("exceeds maximum 64")
    ));

    // Multi-variant upscaling bomb: 100x100 source (10K px) requested at 4 widths of ~6,000px each
    // (each 36 MP < 40 MP max_source_pixels, but aggregate 144 MP > 80 MP max_total_output_pixels).
    let mut png = Vec::new();
    let img = image::DynamicImage::ImageRgb8(image::RgbImage::new(100, 100));
    img.write_to(&mut std::io::Cursor::new(&mut png), image::ImageFormat::Png)
        .expect("png");

    let bomb_widths = [6_000, 6_001, 6_002, 6_003];
    let parallel_err =
        generate_webp_variants_with_limits(&png, &bomb_widths, 80, 0, ImageLimits::default())
            .expect_err("multi-variant upscaling bomb must be rejected in render_all_parallel");
    assert!(
        matches!(parallel_err, ImageVariantError::LimitExceeded(ref m) if m.contains("aggregate output limit")),
        "{parallel_err}"
    );

    let profile_err = crate::profile_webp_variants(&png, &bomb_widths, 80, 0)
        .expect_err("multi-variant upscaling bomb must be rejected in profile_webp_variants");
    assert!(
        matches!(profile_err, ImageVariantError::LimitExceeded(ref m) if m.contains("aggregate output limit")),
        "{profile_err}"
    );
}
