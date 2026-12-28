//! Defensive resource limits preventing decompression bombs and excessive allocations.

use crate::{ImageVariantError, MAX_DIMENSION};

/// Default maximum encoded input payload size (32 MiB).
pub const DEFAULT_MAX_INPUT_BYTES: usize = 32 * 1024 * 1024;

/// Default maximum decoded source pixel count (40 megapixels, ~160 MiB as RGBA8).
pub const DEFAULT_MAX_SOURCE_PIXELS: u64 = 40_000_000;

/// Default maximum target variants produced in one call.
pub const DEFAULT_MAX_VARIANTS: usize = 16;

/// Security and memory limits enforced before allocating decoded pixel buffers.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ImageLimits {
    pub max_input_bytes: usize,
    pub max_source_width: u32,
    pub max_source_height: u32,
    pub max_source_pixels: u64,
    pub max_variants: usize,
}

impl Default for ImageLimits {
    fn default() -> Self {
        Self {
            max_input_bytes: DEFAULT_MAX_INPUT_BYTES,
            max_source_width: MAX_DIMENSION,
            max_source_height: MAX_DIMENSION,
            max_source_pixels: DEFAULT_MAX_SOURCE_PIXELS,
            max_variants: DEFAULT_MAX_VARIANTS,
        }
    }
}

/// Maximum possible pixel area of a valid WebP image (`MAX_DIMENSION * MAX_DIMENSION` = `268_402_689`).
pub const MAX_SOURCE_PIXELS_LIMIT: u64 = (MAX_DIMENSION as u64) * (MAX_DIMENSION as u64);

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

impl ImageLimits {
    /// Checks encoded byte length and requested variant count before touching the decoder.
    pub(crate) fn check_request(
        &self,
        input_bytes: &[u8],
        widths: &[u32],
    ) -> Result<(), ImageVariantError> {
        if input_bytes.len() > self.max_input_bytes {
            return Err(ImageVariantError::LimitExceeded(format!(
                "input size {} bytes exceeds maximum {} bytes",
                input_bytes.len(),
                self.max_input_bytes
            )));
        }

        if widths.len() > self.max_variants {
            return Err(ImageVariantError::LimitExceeded(format!(
                "requested {} variants exceeds maximum {}",
                widths.len(),
                self.max_variants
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

        if self.max_source_width == 0 || self.max_source_height == 0 {
            return Err(ImageVariantError::LimitExceeded(
                "configured source dimension limits must be positive".to_owned(),
            ));
        }

        if width > self.max_source_width || height > self.max_source_height {
            return Err(ImageVariantError::LimitExceeded(format!(
                "source dimensions {width}x{height} exceed limit {}x{}",
                self.max_source_width, self.max_source_height
            )));
        }

        let pixels = u64::from(width).saturating_mul(u64::from(height));
        if pixels > self.max_source_pixels {
            return Err(ImageVariantError::LimitExceeded(format!(
                "source image has {pixels} pixels, exceeding decompression-bomb limit {}",
                self.max_source_pixels
            )));
        }

        Ok(())
    }

    /// The memory budget for one decode: 4 bytes/pixel RGBA (capped at `MAX_DIMENSION^2`) plus modest decoder headroom.
    #[must_use]
    pub(crate) fn max_alloc_bytes(&self) -> u64 {
        let effective_pixels = if self.max_source_pixels == 0 {
            0
        } else {
            clamp_source_pixels_limit(self.max_source_pixels)
        };
        effective_pixels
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
        limits.max_image_width = Some(if self.max_source_width == 0 {
            0
        } else {
            clamp_dimension_limit(self.max_source_width, MAX_DIMENSION)
        });
        limits.max_image_height = Some(if self.max_source_height == 0 {
            0
        } else {
            clamp_dimension_limit(self.max_source_height, MAX_DIMENSION)
        });
        limits.max_alloc = Some(self.max_alloc_bytes());
        limits
    }
}

#[cfg(test)]
mod tests;
