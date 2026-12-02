//! Single-decode WebP variant generator for screenshot pipelines.
//!
//! This crate is intentionally independent of PHP and `ext-php-rs` so it can be unit-tested,
//! benchmarked directly, and reused from both native PHP extensions and out-of-process workers.

use std::cell::RefCell;
use std::collections::HashSet;
use std::mem::MaybeUninit;
use std::slice;
use std::thread;
use std::time::Instant;

use fast_image_resize::images::{Image, ImageRef};
use fast_image_resize::{FilterType, PixelType, ResizeAlg, ResizeOptions, Resizer};
use libwebp_sys::{
    WebPConfig, WebPEncode, WebPMemoryWrite, WebPMemoryWriter, WebPMemoryWriterClear,
    WebPMemoryWriterInit, WebPPicture, WebPPictureFree, WebPPictureImportRGB,
    WebPPictureImportRGBA, WebPValidateConfig,
};
use thiserror::Error;

/// Default target widths for responsive screenshot variants.
pub const DEFAULT_WIDTHS: [u32; 3] = [768, 960, 1536];

/// Default lossy WebP quality (matches PHP GD `imagewebp(..., 80)`).
pub const DEFAULT_QUALITY: u8 = 80;

/// Default libwebp compression effort (`method = 4`, identical to PHP GD's fixed `libwebp` default).
pub const DEFAULT_EFFORT: u8 = 4;

/// Maximum permitted output width or height in pixels.
pub const MAX_DIMENSION: u32 = 16_384;

thread_local! {
    static THREAD_RESIZER: RefCell<Resizer> = RefCell::new(Resizer::new());
}

/// Errors returned when input validation, decoding, resizing, or WebP encoding fails.
#[derive(Debug, Error)]
pub enum ImageVariantError {
    #[error("input image bytes cannot be empty")]
    EmptyInput,

    #[error("invalid target widths: {0}")]
    InvalidWidths(String),

    #[error("invalid WebP quality {0}: expected an integer between 1 and 100")]
    InvalidQuality(u8),

    #[error("invalid WebP effort {0}: expected an integer between 0 and 6")]
    InvalidEffort(u8),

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

/// Detailed per-stage timings collected by [`profile_webp_variants`].
#[derive(Debug, Clone)]
pub struct StageProfile {
    pub decode_ms: f64,
    pub variants: Vec<VariantStageTiming>,
    pub total_ms: f64,
}

/// Resize and encode timing for a single output width.
#[derive(Debug, Clone)]
pub struct VariantStageTiming {
    pub width: u32,
    pub height: u32,
    pub resize_ms: f64,
    pub encode_ms: f64,
    pub size_bytes: usize,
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

/// Decodes `input_bytes` once and produces lossy WebP variants at default effort (`method = 4`).
///
/// # Errors
///
/// Returns an [`ImageVariantError`] when validation, decoding, resizing, or encoding fails.
pub fn generate_webp_variants(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
) -> Result<VariantBatch, ImageVariantError> {
    generate_webp_variants_with_effort(input_bytes, widths, quality, DEFAULT_EFFORT)
}

/// Decodes `input_bytes` once and produces lossy WebP variants with an explicit libwebp effort (`0..=6`).
///
/// Optimizations compared to naive per-variant encoding:
/// - Single decode into RGB8 for opaque screenshots (skipping alpha channel resizing/encoding).
/// - Direct YUV420 import (`WebPPicture.use_argb = 0`) avoiding an extra ARGB copy + pass.
/// - `WebPConfig.thread_level = 1` to parallelize macroblock encoding inside large variants.
/// - Thread-local reusable `fast_image_resize::Resizer` scratch buffers.
/// - Largest-width-first scheduling across bounded `std::thread::scope` threads with zero thread leaks.
///
/// # Errors
///
/// Returns an [`ImageVariantError`] if input bytes are empty or corrupt, widths are invalid or
/// duplicate, quality is outside `1..=100`, effort is outside `0..=6`, or resize/encoding fails.
pub fn generate_webp_variants_with_effort(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
    effort: u8,
) -> Result<VariantBatch, ImageVariantError> {
    validate_args(input_bytes, widths, quality, effort)?;
    let source = decode_once(input_bytes)?;
    let (source_width, source_height) = source.dimensions();

    let variants = if widths.len() == 1 {
        vec![render_variant(&source, widths[0], quality, effort)?.0]
    } else {
        // Schedule largest width on the calling thread while smaller widths run in parallel,
        // then restore the caller's exact input ordering.
        let largest_idx = widths
            .iter()
            .enumerate()
            .max_by_key(|(_, w)| *w)
            .map_or(0, |(idx, _)| idx);

        let source_ref = &source;
        thread::scope(|scope| {
            let mut handles = Vec::with_capacity(widths.len() - 1);
            for (idx, &target_width) in widths.iter().enumerate() {
                if idx == largest_idx {
                    continue;
                }
                handles.push((
                    idx,
                    scope.spawn(move || render_variant(source_ref, target_width, quality, effort)),
                ));
            }

            let largest_result = render_variant(source_ref, widths[largest_idx], quality, effort);

            let mut ordered: Vec<Option<WebpVariant>> = vec![None; widths.len()];
            ordered[largest_idx] = Some(largest_result?.0);

            for (idx, handle) in handles {
                let (variant, _) = handle.join().map_err(|_| ImageVariantError::Encode {
                    width: 0,
                    height: 0,
                    reason: "worker thread panicked during variant encoding".to_owned(),
                })??;
                ordered[idx] = Some(variant);
            }

            let results = ordered
                .into_iter()
                .map(|slot| slot.expect("every variant slot is populated"))
                .collect::<Vec<_>>();

            Ok::<Vec<WebpVariant>, ImageVariantError>(results)
        })?
    };

    Ok(VariantBatch {
        source_width,
        source_height,
        variants,
    })
}

/// Runs the pipeline sequentially while recording per-stage decode, resize, and WebP encode timings.
///
/// # Errors
///
/// Returns an [`ImageVariantError`] when validation, decoding, resizing, or encoding fails.
pub fn profile_webp_variants(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
    effort: u8,
) -> Result<(VariantBatch, StageProfile), ImageVariantError> {
    validate_args(input_bytes, widths, quality, effort)?;

    let total_started = Instant::now();
    let decode_started = Instant::now();
    let source = decode_once(input_bytes)?;
    let decode_ms = decode_started.elapsed().as_secs_f64() * 1000.0;
    let (source_width, source_height) = source.dimensions();

    let mut variants = Vec::with_capacity(widths.len());
    let mut timings = Vec::with_capacity(widths.len());

    for &target_width in widths {
        let (variant, timing) = render_variant(&source, target_width, quality, effort)?;
        variants.push(variant);
        timings.push(timing);
    }

    let total_ms = total_started.elapsed().as_secs_f64() * 1000.0;

    Ok((
        VariantBatch {
            source_width,
            source_height,
            variants,
        },
        StageProfile {
            decode_ms,
            variants: timings,
            total_ms,
        },
    ))
}

fn validate_args(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
    effort: u8,
) -> Result<(), ImageVariantError> {
    if input_bytes.is_empty() {
        return Err(ImageVariantError::EmptyInput);
    }

    if !(1..=100).contains(&quality) {
        return Err(ImageVariantError::InvalidQuality(quality));
    }

    if effort > 6 {
        return Err(ImageVariantError::InvalidEffort(effort));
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

    Ok(())
}

fn decode_once(input_bytes: &[u8]) -> Result<DecodedPixels, ImageVariantError> {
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

    Ok(source)
}

fn render_variant(
    source: &DecodedPixels,
    target_width: u32,
    quality: u8,
    effort: u8,
) -> Result<(WebpVariant, VariantStageTiming), ImageVariantError> {
    let (source_width, source_height) = source.dimensions();
    let target_height = proportional_height(source_width, source_height, target_width);

    let (resize_ms, encode_ms, encoded) =
        if target_width == source_width && target_height == source_height {
            let encode_started = Instant::now();
            let bytes = encode_webp_yuv(
                source.raw(),
                source.has_alpha(),
                target_width,
                target_height,
                quality,
                effort,
            )?;
            (0.0, encode_started.elapsed().as_secs_f64() * 1000.0, bytes)
        } else {
            let resize_started = Instant::now();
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

            let resize_options =
                ResizeOptions::new().resize_alg(ResizeAlg::Convolution(FilterType::CatmullRom));
            let mut dst = Image::new(target_width, target_height, source.pixel_type());

            THREAD_RESIZER.with(|cell| {
                cell.borrow_mut()
                    .resize(&src_view, &mut dst, Some(&resize_options))
                    .map_err(|error| ImageVariantError::Resize {
                        width: target_width,
                        height: target_height,
                        reason: error.to_string(),
                    })
            })?;
            let resize_ms = resize_started.elapsed().as_secs_f64() * 1000.0;

            let encode_started = Instant::now();
            let bytes = encode_webp_yuv(
                dst.buffer(),
                source.has_alpha(),
                target_width,
                target_height,
                quality,
                effort,
            )?;
            let encode_ms = encode_started.elapsed().as_secs_f64() * 1000.0;

            (resize_ms, encode_ms, bytes)
        };

    let size_bytes = encoded.len();

    Ok((
        WebpVariant {
            width: target_width,
            height: target_height,
            bytes: encoded,
        },
        VariantStageTiming {
            width: target_width,
            height: target_height,
            resize_ms,
            encode_ms,
            size_bytes,
        },
    ))
}

struct PictureGuard(WebPPicture);

impl Drop for PictureGuard {
    fn drop(&mut self) {
        unsafe {
            WebPPictureFree(&raw mut self.0);
        }
    }
}

struct WriterGuard(WebPMemoryWriter);

impl Drop for WriterGuard {
    fn drop(&mut self) {
        unsafe {
            WebPMemoryWriterClear(&raw mut self.0);
        }
    }
}

/// Encodes RGB or RGBA pixels directly into lossy YUV420 WebP via `libwebp-sys`.
///
/// Setting `picture.use_argb = 0` skips the intermediate ARGB allocation and double color-space
/// pass that `webp::Encoder` performs, while `config.thread_level = 1` enables multi-threaded
/// macroblock encoding inside libwebp.
fn encode_webp_yuv(
    pixels: &[u8],
    has_alpha: bool,
    width: u32,
    height: u32,
    quality: u8,
    effort: u8,
) -> Result<Vec<u8>, ImageVariantError> {
    let bpp: usize = if has_alpha { 4 } else { 3 };
    let expected_len = (width as usize)
        .saturating_mul(height as usize)
        .saturating_mul(bpp);
    if pixels.len() < expected_len {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: format!(
                "pixel buffer too small: expected {expected_len} bytes, got {}",
                pixels.len()
            ),
        });
    }

    let width_i32 = i32::try_from(width).map_err(|_| ImageVariantError::Encode {
        width,
        height,
        reason: "width exceeds i32::MAX".to_owned(),
    })?;
    let height_i32 = i32::try_from(height).map_err(|_| ImageVariantError::Encode {
        width,
        height,
        reason: "height exceeds i32::MAX".to_owned(),
    })?;
    let stride = width_i32
        .checked_mul(i32::try_from(bpp).unwrap_or(4))
        .ok_or_else(|| ImageVariantError::Encode {
            width,
            height,
            reason: "stride overflow".to_owned(),
        })?;

    let mut config = WebPConfig::new().map_err(|()| ImageVariantError::Encode {
        width,
        height,
        reason: "failed to initialize WebPConfig".to_owned(),
    })?;
    config.lossless = 0;
    config.quality = f32::from(quality);
    config.method = i32::from(effort);
    config.alpha_compression = 1;
    config.thread_level = 1;

    let valid = unsafe { WebPValidateConfig(&raw const config) };
    if valid == 0 {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: "libwebp rejected WebPConfig".to_owned(),
        });
    }

    let mut picture = PictureGuard(WebPPicture::new().map_err(|()| ImageVariantError::Encode {
        width,
        height,
        reason: "failed to initialize WebPPicture".to_owned(),
    })?);
    picture.0.use_argb = 0;
    picture.0.width = width_i32;
    picture.0.height = height_i32;

    let imported = unsafe {
        if has_alpha {
            WebPPictureImportRGBA(&raw mut picture.0, pixels.as_ptr(), stride)
        } else {
            WebPPictureImportRGB(&raw mut picture.0, pixels.as_ptr(), stride)
        }
    };
    if imported == 0 {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: "libwebp failed to import pixels into YUV420 picture".to_owned(),
        });
    }

    let mut writer_raw = MaybeUninit::<WebPMemoryWriter>::uninit();
    unsafe {
        WebPMemoryWriterInit(writer_raw.as_mut_ptr());
    }
    let mut writer = WriterGuard(unsafe { writer_raw.assume_init() });

    picture.0.writer = Some(WebPMemoryWrite);
    picture.0.custom_ptr = (&raw mut writer.0).cast();

    let ok = unsafe { WebPEncode(&raw const config, &raw mut picture.0) };
    if ok == 0 || writer.0.mem.is_null() || writer.0.size < 12 {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: format!("libwebp encode failed (code {:?})", picture.0.error_code),
        });
    }

    let bytes = unsafe { slice::from_raw_parts(writer.0.mem, writer.0.size) }.to_vec();
    if &bytes[0..4] != b"RIFF" || &bytes[8..12] != b"WEBP" {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: "libwebp produced an invalid WebP header".to_owned(),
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
    fn supports_fast_effort_preset_and_rejects_invalid_inputs() {
        assert!(matches!(
            generate_webp_variants(&[], &DEFAULT_WIDTHS, 80),
            Err(ImageVariantError::EmptyInput)
        ));
        assert!(matches!(
            generate_webp_variants(b"not an image", &DEFAULT_WIDTHS, 80),
            Err(ImageVariantError::Decode(_))
        ));

        let png = synthetic_rgb_png(320, 180);
        let fast = generate_webp_variants_with_effort(&png, &[160], 80, 2)
            .expect("effort=2 should produce valid WebP");
        assert_eq!(fast.variants[0].width, 160);
        assert_eq!(fast.variants[0].height, 90);

        assert!(matches!(
            generate_webp_variants_with_effort(&png, &[160], 80, 7),
            Err(ImageVariantError::InvalidEffort(7))
        ));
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
