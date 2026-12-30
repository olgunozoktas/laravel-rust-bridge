//! Defensive resource limits preventing decompression bombs and excessive allocations.

use crate::{ImageVariantError, MAX_DIMENSION};

/// Default maximum encoded input payload size (32 MiB).
pub const DEFAULT_MAX_INPUT_BYTES: usize = 32 * 1024 * 1024;

/// Hard upper bound on `max_input_bytes` per call (128 MiB), preventing extreme values from disabling pre-decode caps.
pub const MAX_ALLOWED_INPUT_BYTES: usize = 128 * 1024 * 1024;

/// Default maximum decoded source pixel count (40 megapixels, ~160 MiB as RGBA8).
pub const DEFAULT_MAX_SOURCE_PIXELS: u64 = 40_000_000;

/// Default maximum target variants produced in one call.
pub const DEFAULT_MAX_VARIANTS: usize = 16;

/// Hard upper bound on `max_variants` per call (`64`), preventing extreme values from bypassing bounds.
pub const MAX_ALLOWED_VARIANTS: usize = 64;

/// Default maximum aggregate output pixel count across all variants in one call (80 megapixels).
pub const DEFAULT_MAX_TOTAL_OUTPUT_PIXELS: u64 = 80_000_000;

/// Security and memory limits enforced before allocating decoded pixel buffers.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ImageLimits {
    pub max_input_bytes: usize,
    pub max_source_width: u32,
    pub max_source_height: u32,
    pub max_source_pixels: u64,
    pub max_variants: usize,
    pub max_total_output_pixels: u64,
}

impl Default for ImageLimits {
    fn default() -> Self {
        Self {
            max_input_bytes: DEFAULT_MAX_INPUT_BYTES,
            max_source_width: MAX_DIMENSION,
            max_source_height: MAX_DIMENSION,
            max_source_pixels: DEFAULT_MAX_SOURCE_PIXELS,
            max_variants: DEFAULT_MAX_VARIANTS,
            max_total_output_pixels: DEFAULT_MAX_TOTAL_OUTPUT_PIXELS,
        }
    }
}

/// Maximum possible pixel area of a valid WebP image (`MAX_DIMENSION * MAX_DIMENSION` = `268_402_689`).
pub const MAX_SOURCE_PIXELS_LIMIT: u64 = (MAX_DIMENSION as u64) * (MAX_DIMENSION as u64);

/// Hard upper bound on aggregate output pixels across all variants in one call (`4 * MAX_DIMENSION^2`).
pub const MAX_TOTAL_OUTPUT_PIXELS_LIMIT: u64 = MAX_SOURCE_PIXELS_LIMIT * 4;

/// Clamps a configured `max_input_bytes` limit to `[1, 134_217_728]` (`128 MiB`, formally verified by AnTT),
/// preventing extreme values such as `usize::MAX` from disabling pre-decode byte caps.
///
/// @antt ensures: result >= 1 && result <= 134217728
#[must_use]
pub const fn clamp_max_input_bytes_limit(requested: usize) -> usize {
    if requested < 1 {
        1
    } else if requested > 134_217_728 {
        134_217_728
    } else {
        requested
    }
}

const _: () = assert!(MAX_ALLOWED_INPUT_BYTES == 134_217_728);

/// Clamps a configured source dimension limit to `[1, max_dim]` (formally verified by AnTT).
///
/// @antt requires: requested >= 1 && max_dim >= 1
/// @antt ensures: result >= 1 && result <= max_dim && result <= requested
#[must_use]
pub const fn clamp_dimension_limit(requested: u32, max_dim: u32) -> u32 {
    if requested > max_dim {
        max_dim
    } else {
        requested
    }
}

/// Clamps a configured source pixel limit to `[1, 268_402_689]` (`MAX_DIMENSION^2`, formally verified by AnTT),
/// preventing extreme values such as `u64::MAX` from disabling codec `max_alloc` bounds.
///
/// @antt ensures: result >= 1 && result <= 268402689
#[must_use]
pub const fn clamp_source_pixels_limit(requested: u64) -> u64 {
    if requested < 1 {
        1
    } else if requested > 268_402_689 {
        268_402_689
    } else {
        requested
    }
}

const _: () = assert!(MAX_SOURCE_PIXELS_LIMIT == 268_402_689);

/// Clamps a configured `max_variants` limit to `[1, 64]` (formally verified by AnTT).
///
/// @antt ensures: result >= 1 && result <= 64
#[must_use]
pub const fn clamp_max_variants_limit(requested: usize) -> usize {
    if requested < 1 {
        1
    } else if requested > 64 {
        64
    } else {
        requested
    }
}

const _: () = assert!(MAX_ALLOWED_VARIANTS == 64);

/// Clamps a configured aggregate output pixel limit to `[1, 1_073_610_756]` (`4 * MAX_DIMENSION^2`,
/// formally verified by AnTT), preventing extreme values such as `u64::MAX` from disabling aggregate bounds.
///
/// @antt ensures: result >= 1 && result <= 1073610756
#[must_use]
pub const fn clamp_total_output_pixels_limit(requested: u64) -> u64 {
    if requested < 1 {
        1
    } else if requested > 1_073_610_756 {
        1_073_610_756
    } else {
        requested
    }
}

const _: () = assert!(MAX_TOTAL_OUTPUT_PIXELS_LIMIT == 1_073_610_756);

impl ImageLimits {
    /// Returns the effective upper-clamped `max_input_bytes` bound (0 remains 0).
    #[must_use]
    pub const fn effective_max_input_bytes(&self) -> usize {
        if self.max_input_bytes == 0 {
            0
        } else {
            clamp_max_input_bytes_limit(self.max_input_bytes)
        }
    }

    /// Returns the effective upper-clamped `max_source_width` bound (0 remains 0).
    #[must_use]
    pub const fn effective_max_source_width(&self) -> u32 {
        if self.max_source_width == 0 {
            0
        } else {
            clamp_dimension_limit(self.max_source_width, MAX_DIMENSION)
        }
    }

    /// Returns the effective upper-clamped `max_source_height` bound (0 remains 0).
    #[must_use]
    pub const fn effective_max_source_height(&self) -> u32 {
        if self.max_source_height == 0 {
            0
        } else {
            clamp_dimension_limit(self.max_source_height, MAX_DIMENSION)
        }
    }

    /// Returns the effective upper-clamped `max_source_pixels` bound (0 remains 0).
    #[must_use]
    pub const fn effective_max_source_pixels(&self) -> u64 {
        if self.max_source_pixels == 0 {
            0
        } else {
            clamp_source_pixels_limit(self.max_source_pixels)
        }
    }

    /// Returns the effective upper-clamped `max_variants` bound (0 remains 0).
    #[must_use]
    pub const fn effective_max_variants(&self) -> usize {
        if self.max_variants == 0 {
            0
        } else {
            clamp_max_variants_limit(self.max_variants)
        }
    }

    /// Returns the effective upper-clamped `max_total_output_pixels` bound (0 remains 0).
    #[must_use]
    pub const fn effective_max_total_output_pixels(&self) -> u64 {
        if self.max_total_output_pixels == 0 {
            0
        } else {
            clamp_total_output_pixels_limit(self.max_total_output_pixels)
        }
    }

    /// Checks encoded byte length and requested variant count before touching the decoder.
    pub(crate) fn check_request(
        &self,
        input_bytes: &[u8],
        widths: &[u32],
    ) -> Result<(), ImageVariantError> {
        let effective_max_input_bytes = self.effective_max_input_bytes();
        if input_bytes.len() > effective_max_input_bytes {
            return Err(ImageVariantError::LimitExceeded(format!(
                "input size {} bytes exceeds maximum {} bytes",
                input_bytes.len(),
                effective_max_input_bytes
            )));
        }

        let effective_max_variants = self.effective_max_variants();
        if widths.len() > effective_max_variants {
            return Err(ImageVariantError::LimitExceeded(format!(
                "requested {} variants exceeds maximum {}",
                widths.len(),
                effective_max_variants
            )));
        }

        Ok(())
    }

    /// Checks image header dimensions before allocating full pixel buffers.
    pub(crate) fn check_dimensions(
        &self,
        width: u32,
        height: u32,
    ) -> Result<(), ImageVariantError> {
        if width == 0 || height == 0 {
            return Err(ImageVariantError::Decode(
                "decoded image has zero width or height".to_owned(),
            ));
        }

        let max_width = self.effective_max_source_width();
        let max_height = self.effective_max_source_height();
        if max_width == 0 || max_height == 0 {
            return Err(ImageVariantError::LimitExceeded(
                "configured source dimension limits must be positive".to_owned(),
            ));
        }

        if width > max_width || height > max_height {
            return Err(ImageVariantError::LimitExceeded(format!(
                "source dimensions {width}x{height} exceed limit {max_width}x{max_height}"
            )));
        }

        let max_pixels = self.effective_max_source_pixels();
        let pixels = u64::from(width).saturating_mul(u64::from(height));
        if pixels > max_pixels {
            return Err(ImageVariantError::LimitExceeded(format!(
                "source image has {pixels} pixels, exceeding decompression-bomb limit {max_pixels}"
            )));
        }

        Ok(())
    }

    /// The memory budget for one decode: 4 bytes/pixel RGBA (capped at `MAX_DIMENSION^2`) plus modest decoder headroom.
    #[must_use]
    pub(crate) fn max_alloc_bytes(&self) -> u64 {
        self.effective_max_source_pixels()
            .saturating_mul(4)
            .saturating_add(32 * 1024 * 1024)
    }

    /// Checks the decoder's output buffer plus the 8-bit conversion buffer against [`Self::max_alloc_bytes`].
    ///
    /// `DynamicImage::from_decoder` does not apply `max_alloc` itself (only `ImageReader::decode` does), so a
    /// 16-bit image could allocate twice the RGBA8 size and then a second buffer for the conversion.
    pub(crate) fn check_decode_budget(
        &self,
        decoder_bytes: u64,
        conversion_bytes: u64,
    ) -> Result<(), ImageVariantError> {
        let needed = decoder_bytes.saturating_add(conversion_bytes);
        let budget = self.max_alloc_bytes();
        if needed > budget {
            return Err(ImageVariantError::LimitExceeded(format!(
                "decoding needs {needed} bytes, exceeding the allocation limit {budget} bytes"
            )));
        }
        Ok(())
    }

    /// Builds an `image::Limits` instance matching these bounds for the underlying codec.
    #[must_use]
    pub(crate) fn to_codec_limits(self) -> image::Limits {
        let mut limits = image::Limits::default();
        limits.max_image_width = Some(self.effective_max_source_width());
        limits.max_image_height = Some(self.effective_max_source_height());
        limits.max_alloc = Some(self.max_alloc_bytes());
        limits
    }
}

#[cfg(test)]
mod tests;
