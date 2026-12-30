//! Thin `ext-php-rs` binding layer (PHP 8.2–8.6 via `ext-php-rs 0.17.1`).
//!
//! All domain logic lives in separate pure-Rust crates (`bridge-image-variants`, etc.).
//! This crate only marshals PHP arguments, calls the core crate, and maps results/errors back to PHP.

#![cfg_attr(windows, feature(abi_vectorcall))]

use std::panic::{AssertUnwindSafe, catch_unwind};

use bridge_image_variants::{
    DEFAULT_EFFORT, ImageLimits, ImageVariantError, MAX_ALLOWED_INPUT_BYTES, MAX_ALLOWED_VARIANTS,
    MAX_DIMENSION, MAX_SOURCE_PIXELS_LIMIT, MAX_TOTAL_OUTPUT_PIXELS_LIMIT, clamp_dimension_limit,
    clamp_max_input_bytes_limit, clamp_max_variants_limit, clamp_source_pixels_limit,
    clamp_total_output_pixels_limit, generate_webp_variants_with_limits,
};
use ext_php_rs::binary::Binary;
use ext_php_rs::binary_slice::BinarySlice;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

/// ABI contract version checked by PHP's `NativeExtensionDetector`.
/// Increment whenever exported function signatures or return array shapes change incompatibly.
pub const ABI_VERSION: i64 = 1;

/// Returns the compiled extension crate version (e.g. `"0.15.0"`).
#[php_function]
pub fn laravel_rust_image_variants_version() -> PhpResult<&'static str> {
    catch_unwind(|| env!("CARGO_PKG_VERSION")).map_err(|_| {
        PhpException::from_message(
            "PROCESSING_ERROR: unexpected panic inside native Rust extension".to_owned(),
        )
    })
}

/// Returns the integer ABI contract version supported by this compiled extension.
#[php_function]
pub fn laravel_rust_image_variants_abi_version() -> PhpResult<i64> {
    catch_unwind(|| ABI_VERSION).map_err(|_| {
        PhpException::from_message(
            "PROCESSING_ERROR: unexpected panic inside native Rust extension".to_owned(),
        )
    })
}

/// Decodes screenshot bytes once and returns lossy WebP variants for all requested widths.
///
/// Optional `effort` (`0..=6`, default `4`) controls libwebp's compression method; `4` matches PHP
/// GD's fixed default while lower values (e.g. `2`) trade a small byte increase for faster encoding.
/// Optional `limits` overrides default security limits (`max_input_bytes`, `max_source_width`,
/// `max_source_height`, `max_source_pixels`, `max_variants`, `max_total_output_pixels`).
#[php_function]
pub fn laravel_rust_image_variants_generate_webp_variants(
    image_bytes: BinarySlice<'_, u8>,
    widths: &ZendHashTable,
    quality: i64,
    effort: Option<i64>,
    limits: Option<&ZendHashTable>,
) -> PhpResult<ext_php_rs::boxed::ZBox<ZendHashTable>> {
    // Never allow a Rust panic to unwind across the Zend Engine C ABI boundary.
    // Accept `widths: &ZendHashTable` so `limits.max_variants` is checked inside `catch_unwind`
    // BEFORE allocating any Rust `Vec`, preventing pre-guard FFI OOM from oversized PHP arrays.
    let outcome = catch_unwind(AssertUnwindSafe(|| {
        run_generate_webp_variants(image_bytes.as_ref(), widths, quality, effort, limits)
    }));

    match outcome {
        Ok(result) => result,
        Err(_) => Err(PhpException::from_message(
            "PROCESSING_ERROR: unexpected panic inside native Rust extension".to_owned(),
        )),
    }
}

fn run_generate_webp_variants(
    image_bytes: &[u8],
    widths: &ZendHashTable,
    quality: i64,
    effort: Option<i64>,
    limits_table: Option<&ZendHashTable>,
) -> PhpResult<ext_php_rs::boxed::ZBox<ZendHashTable>> {
    let limits = parse_limits(limits_table)?;

    let effective_max_input_bytes = limits.effective_max_input_bytes();
    if image_bytes.len() > effective_max_input_bytes {
        return Err(PhpException::from_message(format!(
            "INVALID_INPUT: image security limit exceeded: input size {} bytes exceeds maximum {} bytes",
            image_bytes.len(),
            effective_max_input_bytes
        )));
    }

    if widths.len() > limits.effective_max_variants() {
        return Err(PhpException::from_message(format!(
            "INVALID_INPUT: image security limit exceeded: requested {} variants exceeds maximum {}",
            widths.len(),
            limits.effective_max_variants()
        )));
    }

    let mut target_widths = Vec::with_capacity(widths.len());
    for (_, zv) in widths.iter() {
        let Some(width) = Zval::long(zv) else {
            return Err(PhpException::from_message(
                "INVALID_INPUT: every target width must be a positive 32-bit integer".to_owned(),
            ));
        };
        if width <= 0 || width > i64::from(u32::MAX) {
            return Err(PhpException::from_message(format!(
                "INVALID_INPUT: width {width} must be a positive 32-bit integer"
            )));
        }
        #[expect(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
        target_widths.push(width as u32);
    }

    if !(1..=100).contains(&quality) {
        return Err(PhpException::from_message(format!(
            "INVALID_INPUT: invalid WebP quality {quality}: expected an integer between 1 and 100"
        )));
    }
    #[expect(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
    let quality_u8 = quality as u8;

    let effort_i64 = effort.unwrap_or(i64::from(DEFAULT_EFFORT));
    if !(0..=6).contains(&effort_i64) {
        return Err(PhpException::from_message(format!(
            "INVALID_INPUT: invalid WebP effort {effort_i64}: expected an integer between 0 and 6"
        )));
    }
    #[expect(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
    let effort_u8 = effort_i64 as u8;

    let batch = generate_webp_variants_with_limits(
        image_bytes,
        &target_widths,
        quality_u8,
        effort_u8,
        limits,
    )
    .map_err(map_image_error)?;

    let mut variants_table =
        ZendHashTable::with_capacity(u32::try_from(batch.variants.len()).unwrap_or(u32::MAX));

    for variant in batch.variants {
        let size_bytes = i64::try_from(variant.bytes.len()).unwrap_or(i64::MAX);
        let mut entry = ZendHashTable::with_capacity(4);
        entry.insert("width", i64::from(variant.width))?;
        entry.insert("height", i64::from(variant.height))?;
        entry.insert("size_bytes", size_bytes)?;
        entry.insert("bytes", Binary::from(variant.bytes))?;
        variants_table.insert_at_index(i64::from(variant.width), entry)?;
    }

    let mut result = ZendHashTable::with_capacity(3);
    result.insert("source_width", i64::from(batch.source_width))?;
    result.insert("source_height", i64::from(batch.source_height))?;
    result.insert("variants", variants_table)?;

    Ok(result)
}

fn parse_limits(table: Option<&ZendHashTable>) -> PhpResult<ImageLimits> {
    let mut limits = ImageLimits::default();
    let Some(table) = table else {
        return Ok(limits);
    };

    if let Some(value) = extract_positive_limit(table, "max_input_bytes")? {
        let requested = usize::try_from(value).unwrap_or(MAX_ALLOWED_INPUT_BYTES);
        limits.max_input_bytes = clamp_max_input_bytes_limit(requested);
    }
    if let Some(value) = extract_positive_limit(table, "max_source_width")? {
        let requested = u32::try_from(value).unwrap_or(MAX_DIMENSION);
        limits.max_source_width = clamp_dimension_limit(requested, MAX_DIMENSION);
    }
    if let Some(value) = extract_positive_limit(table, "max_source_height")? {
        let requested = u32::try_from(value).unwrap_or(MAX_DIMENSION);
        limits.max_source_height = clamp_dimension_limit(requested, MAX_DIMENSION);
    }
    if let Some(value) = extract_positive_limit(table, "max_source_pixels")? {
        let requested = u64::try_from(value).unwrap_or(MAX_SOURCE_PIXELS_LIMIT);
        limits.max_source_pixels = clamp_source_pixels_limit(requested);
    }
    if let Some(value) = extract_positive_limit(table, "max_variants")? {
        let requested = usize::try_from(value).unwrap_or(MAX_ALLOWED_VARIANTS);
        limits.max_variants = clamp_max_variants_limit(requested);
    }
    if let Some(value) = extract_positive_limit(table, "max_total_output_pixels")? {
        let requested = u64::try_from(value).unwrap_or(MAX_TOTAL_OUTPUT_PIXELS_LIMIT);
        limits.max_total_output_pixels = clamp_total_output_pixels_limit(requested);
    }

    Ok(limits)
}

fn extract_positive_limit(table: &ZendHashTable, key: &str) -> PhpResult<Option<i64>> {
    let Some(zv) = table.get(key) else {
        return Ok(None);
    };
    let Some(value) = Zval::long(zv) else {
        return Err(PhpException::from_message(format!(
            "INVALID_INPUT: limit `{key}` must be a positive integer"
        )));
    };
    if value <= 0 {
        return Err(PhpException::from_message(format!(
            "INVALID_INPUT: limit `{key}` must be a positive integer"
        )));
    }
    Ok(Some(value))
}

fn map_image_error(error: ImageVariantError) -> PhpException {
    match error {
        ImageVariantError::EmptyInput
        | ImageVariantError::InvalidWidths(_)
        | ImageVariantError::InvalidQuality(_)
        | ImageVariantError::InvalidEffort(_)
        | ImageVariantError::LimitExceeded(_)
        | ImageVariantError::Decode(_) => {
            PhpException::from_message(format!("INVALID_INPUT: {error}"))
        }
        ImageVariantError::Resize { .. } | ImageVariantError::Encode { .. } => {
            PhpException::from_message(format!("PROCESSING_ERROR: {error}"))
        }
    }
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .name("laravel_rust_image_variants")
        .function(wrap_function!(laravel_rust_image_variants_version))
        .function(wrap_function!(laravel_rust_image_variants_abi_version))
        .function(wrap_function!(
            laravel_rust_image_variants_generate_webp_variants
        ))
}
