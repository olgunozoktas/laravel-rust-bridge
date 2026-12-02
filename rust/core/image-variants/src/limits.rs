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

    /// Builds an `image::Limits` instance matching these bounds for the underlying codec.
    #[must_use]
    pub(crate) fn to_codec_limits(&self) -> image::Limits {
        let mut limits = image::Limits::default();
        limits.max_image_width = Some(self.max_source_width);
        limits.max_image_height = Some(self.max_source_height);
        // Allow up to 4 bytes/pixel RGBA + modest decoder working headroom.
        let alloc_bytes = self
            .max_source_pixels
            .saturating_mul(4)
            .saturating_add(32 * 1024 * 1024);
        limits.max_alloc = Some(alloc_bytes);
        limits
    }
}
