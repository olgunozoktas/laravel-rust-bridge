//! Single-decode WebP variant generator for screenshot pipelines.
//!
//! This crate is intentionally independent of PHP and `ext-php-rs` so it can be unit-tested,
//! benchmarked directly, and reused from both native PHP extensions and out-of-process workers.

use std::collections::HashSet;
use std::thread;

use fast_image_resize::images::{Image, ImageRef};
use fast_image_resize::{FilterType, PixelType, ResizeAlg, ResizeOptions, Resizer};
use thiserror::Error;

/// Default target widths for responsive screenshot variants.
pub const DEFAULT_WIDTHS: [u32; 3] = [768, 960, 1536];

/// Default lossy WebP quality (matches PHP GD `imagewebp(..., 80)`).
pub const DEFAULT_QUALITY: u8 = 80;

/// Maximum permitted output width or height in pixels.
pub const MAX_DIMENSION: u32 = 16_384;

/// Errors returned when input validation, decoding, resizing, or WebP encoding fails.
#[derive(Debug, Error)]
pub enum ImageVariantError {
    #[error("input image bytes cannot be empty")]
    EmptyInput,

    #[error("invalid target widths: {0}")]
    InvalidWidths(String),

    #[error("invalid WebP quality {0}: expected an integer between 1 and 100")]
    InvalidQuality(u8),

    #[error("failed to decode input image: {0}")]
    Decode(String),

    #[error("failed to resize image to {width}x{height}: {reason}")]
    Resize {
        width: u32,
        height: u32,
        reason: String,
    },

    #[error("failed to encode {width}x{height} WebP variant: {reason}")]
    Encode {
        width: u32,
        height: u32,
        reason: String,
    },
}

/// A single generated WebP variant.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct WebpVariant {
    pub width: u32,
    pub height: u32,
    pub bytes: Vec<u8>,
}

/// Output batch containing source metadata and every requested WebP variant.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct VariantBatch {
    pub source_width: u32,
    pub source_height: u32,
    pub variants: Vec<WebpVariant>,
}

enum DecodedPixels {
    Rgb {
        width: u32,
        height: u32,
        data: Vec<u8>,
    },
    Rgba {
        width: u32,
        height: u32,
        data: Vec<u8>,
    },
}

impl DecodedPixels {
    fn dimensions(&self) -> (u32, u32) {
        match self {
            Self::Rgb { width, height, .. } | Self::Rgba { width, height, .. } => (*width, *height),
        }
    }

    fn pixel_type(&self) -> PixelType {
        match self {
            Self::Rgb { .. } => PixelType::U8x3,
            Self::Rgba { .. } => PixelType::U8x4,
        }
    }

    fn raw(&self) -> &[u8] {
        match self {
            Self::Rgb { data, .. } | Self::Rgba { data, .. } => data,
        }
    }

    fn has_alpha(&self) -> bool {
        matches!(self, Self::Rgba { .. })
    }
}

/// Computes the proportional height for a target width using the same rounding rule as the PHP fallback.
#[must_use]
pub fn proportional_height(source_width: u32, source_height: u32, target_width: u32) -> u32 {
    if target_width == source_width {
        return source_height;
    }

    let scaled = (f64::from(source_height) * f64::from(target_width)) / f64::from(source_width);
    let rounded = scaled.round().max(1.0);
    #[expect(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
    let height = rounded as u32;
    height.min(MAX_DIMENSION)
}

/// Decodes `input_bytes` once and produces lossy WebP variants for each width in `widths`.
///
/// Uses RGB8 when the source image has no alpha channel (standard screenshots and JPEGs) and RGBA8
/// when alpha is present. When multiple widths are requested, variants resize and encode in
/// parallel using bounded scoped threads so no background threads outlive the PHP call.
///
/// # Errors
///
/// Returns an [`ImageVariantError`] if input bytes are empty or corrupt, widths are empty/zero/duplicate
/// or exceed [`MAX_DIMENSION`], quality is outside `1..=100`, or resize/encoding fails.
pub fn generate_webp_variants(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
) -> Result<VariantBatch, ImageVariantError> {
    if input_bytes.is_empty() {
        return Err(ImageVariantError::EmptyInput);
    }

    if !(1..=100).contains(&quality) {
        return Err(ImageVariantError::InvalidQuality(quality));
    }

    if widths.is_empty() {
        return Err(ImageVariantError::InvalidWidths(
            "at least one target width is required".to_owned(),
        ));
    }

    let mut seen = HashSet::with_capacity(widths.len());
    for &width in widths {
        if width == 0 || width > MAX_DIMENSION {
            return Err(ImageVariantError::InvalidWidths(format!(
                "width {width} must be between 1 and {MAX_DIMENSION}"
            )));
        }
        if !seen.insert(width) {
            return Err(ImageVariantError::InvalidWidths(format!(
                "duplicate target width {width}"
            )));
        }
    }

    // Decode the screenshot exactly once and reuse the immutable pixel buffer across every variant.
    let decoded = image::load_from_memory(input_bytes)
        .map_err(|error| ImageVariantError::Decode(error.to_string()))?;

    let source = if decoded.color().has_alpha() {
        let rgba = decoded.to_rgba8();
        let (width, height) = rgba.dimensions();
        DecodedPixels::Rgba {
            width,
            height,
            data: rgba.into_raw(),
        }
    } else {
        let rgb = decoded.to_rgb8();
        let (width, height) = rgb.dimensions();
        DecodedPixels::Rgb {
            width,
            height,
            data: rgb.into_raw(),
        }
    };

    let (source_width, source_height) = source.dimensions();
    if source_width == 0 || source_height == 0 {
        return Err(ImageVariantError::Decode(
            "decoded image has zero width or height".to_owned(),
        ));
    }

    let variants = if widths.len() == 1 {
        vec![render_variant(&source, widths[0], quality)?]
    } else {
        let source_ref = &source;
        thread::scope(|scope| {
            let mut handles = Vec::with_capacity(widths.len() - 1);
            for &target_width in &widths[..widths.len() - 1] {
                handles
                    .push(scope.spawn(move || render_variant(source_ref, target_width, quality)));
            }

            // Execute the final variant on the calling thread to avoid spawning an idle extra thread.
            let last_result = render_variant(source_ref, widths[widths.len() - 1], quality);

            let mut results = Vec::with_capacity(widths.len());
            for handle in handles {
                let variant = handle.join().map_err(|_| ImageVariantError::Encode {
                    width: 0,
                    height: 0,
                    reason: "worker thread panicked during variant encoding".to_owned(),
                })??;
                results.push(variant);
            }
            results.push(last_result?);

            Ok::<Vec<WebpVariant>, ImageVariantError>(results)
        })?
    };

    Ok(VariantBatch {
        source_width,
        source_height,
        variants,
    })
}

fn render_variant(
    source: &DecodedPixels,
    target_width: u32,
    quality: u8,
) -> Result<WebpVariant, ImageVariantError> {
    let (source_width, source_height) = source.dimensions();
    let target_height = proportional_height(source_width, source_height, target_width);

    let encoded = if target_width == source_width && target_height == source_height {
        encode_webp(
            source.raw(),
            source.has_alpha(),
            target_width,
            target_height,
            quality,
        )?
    } else {
        let src_view = ImageRef::new(
            source_width,
            source_height,
            source.raw(),
            source.pixel_type(),
        )
        .map_err(|error| ImageVariantError::Resize {
            width: source_width,
            height: source_height,
            reason: error.to_string(),
        })?;

        let mut resizer = Resizer::new();
        let resize_options =
            ResizeOptions::new().resize_alg(ResizeAlg::Convolution(FilterType::CatmullRom));
        let mut dst = Image::new(target_width, target_height, source.pixel_type());

        resizer
            .resize(&src_view, &mut dst, Some(&resize_options))
            .map_err(|error| ImageVariantError::Resize {
                width: target_width,
                height: target_height,
                reason: error.to_string(),
            })?;

        encode_webp(
            dst.buffer(),
            source.has_alpha(),
            target_width,
            target_height,
            quality,
        )?
    };

    Ok(WebpVariant {
        width: target_width,
        height: target_height,
        bytes: encoded,
    })
}

fn encode_webp(
    pixels: &[u8],
    has_alpha: bool,
    width: u32,
    height: u32,
    quality: u8,
) -> Result<Vec<u8>, ImageVariantError> {
    let encoder = if has_alpha {
        webp::Encoder::from_rgba(pixels, width, height)
    } else {
        webp::Encoder::from_rgb(pixels, width, height)
    };
    let webp_memory = encoder.encode(f32::from(quality));
    let bytes = webp_memory.to_vec();
    if bytes.len() < 12 || &bytes[0..4] != b"RIFF" || &bytes[8..12] != b"WEBP" {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: "libwebp produced an invalid WebP payload".to_owned(),
        });
    }

    Ok(bytes)
}

#[cfg(test)]
mod tests {
    use std::io::Cursor;

    use image::{ImageFormat, Rgb, RgbImage, Rgba, RgbaImage};

    use super::*;

    fn synthetic_rgb_png(width: u32, height: u32) -> Vec<u8> {
        let mut img = RgbImage::new(width, height);
        for (x, y, pixel) in img.enumerate_pixels_mut() {
            let r = ((x * 255) / width.max(1)) as u8;
            let g = ((y * 255) / height.max(1)) as u8;
            let b = ((x ^ y) & 0xff) as u8;
            *pixel = Rgb([r, g, b]);
        }

        let mut out = Cursor::new(Vec::new());
        img.write_to(&mut out, ImageFormat::Png)
            .expect("synthetic RGB PNG must encode");
        out.into_inner()
    }

    fn synthetic_rgba_png(width: u32, height: u32) -> Vec<u8> {
        let mut img = RgbaImage::new(width, height);
        for (x, y, pixel) in img.enumerate_pixels_mut() {
            let r = ((x * 255) / width.max(1)) as u8;
            let g = ((y * 255) / height.max(1)) as u8;
            let b = ((x ^ y) & 0xff) as u8;
            let a = if x < width / 2 { 128 } else { 255 };
            *pixel = Rgba([r, g, b, a]);
        }

        let mut out = Cursor::new(Vec::new());
        img.write_to(&mut out, ImageFormat::Png)
            .expect("synthetic RGBA PNG must encode");
        out.into_inner()
    }

    #[test]
    fn generates_three_default_webp_variants_in_one_call() {
        for png in [
            synthetic_rgb_png(1920, 1080),
            synthetic_rgba_png(1920, 1080),
        ] {
            let batch = generate_webp_variants(&png, &DEFAULT_WIDTHS, DEFAULT_QUALITY)
                .expect("valid screenshot should produce variants");

            assert_eq!(batch.source_width, 1920);
            assert_eq!(batch.source_height, 1080);
            assert_eq!(batch.variants.len(), 3);

            let expected = [(768, 432), (960, 540), (1536, 864)];
            for (variant, (expected_w, expected_h)) in batch.variants.iter().zip(expected) {
                assert_eq!(variant.width, expected_w);
                assert_eq!(variant.height, expected_h);
                assert_eq!(&variant.bytes[0..4], b"RIFF");
                assert_eq!(&variant.bytes[8..12], b"WEBP");

                let decoded =
                    image::load_from_memory(&variant.bytes).expect("output WebP must be decodable");
                assert_eq!(decoded.width(), expected_w);
                assert_eq!(decoded.height(), expected_h);
            }
        }
    }

    #[test]
    fn rejects_invalid_inputs() {
        assert!(matches!(
            generate_webp_variants(&[], &DEFAULT_WIDTHS, 80),
            Err(ImageVariantError::EmptyInput)
        ));
        assert!(matches!(
            generate_webp_variants(b"not an image", &DEFAULT_WIDTHS, 80),
            Err(ImageVariantError::Decode(_))
        ));

        let png = synthetic_rgb_png(64, 64);
        assert!(matches!(
            generate_webp_variants(&png, &[], 80),
            Err(ImageVariantError::InvalidWidths(_))
        ));
        assert!(matches!(
            generate_webp_variants(&png, &[0, 768], 80),
            Err(ImageVariantError::InvalidWidths(_))
        ));
        assert!(matches!(
            generate_webp_variants(&png, &[768, 768], 80),
            Err(ImageVariantError::InvalidWidths(_))
        ));
        assert!(matches!(
            generate_webp_variants(&png, &[768], 0),
            Err(ImageVariantError::InvalidQuality(0))
        ));
        assert!(matches!(
            generate_webp_variants(&png, &[768], 101),
            Err(ImageVariantError::InvalidQuality(101))
        ));
    }
}
