//! Thin `ext-php-rs` binding layer for PHP 8.4.
//!
//! All domain logic lives in separate pure-Rust crates (`bridge-image-variants`, etc.).
//! This crate only marshals PHP arguments, calls the core crate, and maps results/errors back to PHP.

#![cfg_attr(windows, feature(abi_vectorcall))]

use bridge_image_variants::{
    DEFAULT_EFFORT, ImageVariantError, generate_webp_variants_with_effort,
};
use ext_php_rs::binary::Binary;
use ext_php_rs::binary_slice::BinarySlice;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendHashTable;

/// ABI contract version checked by PHP's `NativeExtensionDetector`.
/// Increment whenever exported function signatures or return array shapes change incompatibly.
pub const ABI_VERSION: i64 = 1;

/// Returns the compiled extension crate version (e.g. `"0.1.0"`).
#[php_function]
pub fn laravel_rust_bridge_version() -> &'static str {
    env!("CARGO_PKG_VERSION")
}

/// Returns the integer ABI contract version supported by this compiled extension.
#[php_function]
pub fn laravel_rust_bridge_abi_version() -> i64 {
    ABI_VERSION
}

/// Decodes screenshot bytes once and returns lossy WebP variants for all requested widths.
///
/// Optional `effort` (`0..=6`, default `4`) controls libwebp's compression method; `4` matches PHP
/// GD's fixed default while lower values (e.g. `2`) trade a small byte increase for faster encoding.
#[php_function]
pub fn laravel_rust_bridge_generate_webp_variants(
    image_bytes: BinarySlice<'_, u8>,
    widths: Vec<i64>,
    quality: i64,
    effort: Option<i64>,
) -> PhpResult<ext_php_rs::boxed::ZBox<ZendHashTable>> {
    let mut target_widths = Vec::with_capacity(widths.len());
    for width in widths {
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

    let batch = generate_webp_variants_with_effort(
        image_bytes.as_ref(),
        &target_widths,
        quality_u8,
        effort_u8,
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
        .name("laravel_rust_bridge")
        .function(wrap_function!(laravel_rust_bridge_version))
        .function(wrap_function!(laravel_rust_bridge_abi_version))
        .function(wrap_function!(laravel_rust_bridge_generate_webp_variants))
}
