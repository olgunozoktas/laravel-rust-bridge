//! Single-decode WebP variant generator for screenshot pipelines.
//!
//! This crate is intentionally independent of PHP and `ext-php-rs` so it can be unit-tested,
//! benchmarked directly, and reused from both native PHP extensions and out-of-process workers.

mod limits;
mod pool;

use std::cell::RefCell;
use std::collections::HashSet;
use std::io::Cursor;
use std::slice;
use std::sync::Arc;
use std::time::Instant;

use fast_image_resize::images::{Image, ImageRef};
use fast_image_resize::{FilterType, PixelType, ResizeAlg, ResizeOptions, Resizer};
use image::{DynamicImage, ImageDecoder, ImageReader};
use libwebp_sys::{
    WebPConfig, WebPEncode, WebPPicture, WebPPictureFree, WebPPictureImportRGB,
    WebPPictureImportRGBA, WebPValidateConfig,
};
use thiserror::Error;

pub use crate::limits::{
    DEFAULT_MAX_INPUT_BYTES, DEFAULT_MAX_SOURCE_PIXELS, DEFAULT_MAX_TOTAL_OUTPUT_PIXELS,
    DEFAULT_MAX_VARIANTS, ImageLimits, MAX_ALLOWED_INPUT_BYTES, MAX_ALLOWED_VARIANTS,
    MAX_SOURCE_PIXELS_LIMIT, MAX_TOTAL_OUTPUT_PIXELS_LIMIT, clamp_dimension_limit,
    clamp_max_input_bytes_limit, clamp_max_variants_limit, clamp_source_pixels_limit,
    clamp_total_output_pixels_limit,
};

/// Default target widths for responsive screenshot variants.
pub const DEFAULT_WIDTHS: [u32; 3] = [768, 960, 1536];

/// Default lossy WebP quality (matches PHP GD `imagewebp(..., 80)`).
pub const DEFAULT_QUALITY: u8 = 80;

/// Default libwebp compression effort (`method = 4`, identical to PHP GD's fixed `libwebp` default).
pub const DEFAULT_EFFORT: u8 = 4;

/// Maximum permitted source or output width or height in pixels: libwebp's `WEBP_MAX_DIMENSION` (16383), so no
/// buffer is allocated for an image that the encoder must refuse.
pub const MAX_DIMENSION: u32 = 16_383;

/// Maximum scratch buffer retained per worker thread between calls (16 MiB).
const MAX_RETAINED_SCRATCH_BYTES: usize = 16 * 1024 * 1024;

/// Pixel count threshold above which libwebp's internal multi-threaded encoder is enabled.
/// Keeps smaller variants (768x432, 960x540) free of pthread wake overhead while accelerating 1536x864+.
const LIBWEBP_MT_PIXEL_THRESHOLD: usize = 600_000;

thread_local! {
    static THREAD_RESIZER: RefCell<Resizer> = RefCell::new(Resizer::new());
    static THREAD_SCRATCH: RefCell<Vec<u8>> = const { RefCell::new(Vec::new()) };
}

/// Errors returned when input validation, security limits, decoding, resizing, or encoding fails.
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

    #[error("image security limit exceeded: {0}")]
    LimitExceeded(String),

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

pub(crate) enum DecodedPixels {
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
    pub(crate) fn dimensions(&self) -> (u32, u32) {
        match self {
            Self::Rgb { width, height, .. } | Self::Rgba { width, height, .. } => (*width, *height),
        }
    }

    pub(crate) fn pixel_type(&self) -> PixelType {
        match self {
            Self::Rgb { .. } => PixelType::U8x3,
            Self::Rgba { .. } => PixelType::U8x4,
        }
    }

    pub(crate) fn raw(&self) -> &[u8] {
        match self {
            Self::Rgb { data, .. } | Self::Rgba { data, .. } => data,
        }
    }

    pub(crate) fn has_alpha(&self) -> bool {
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
/// Returns an [`ImageVariantError`] when validation, security limits, decoding, resizing, or encoding fails.
pub fn generate_webp_variants(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
) -> Result<VariantBatch, ImageVariantError> {
    generate_webp_variants_with_limits(
        input_bytes,
        widths,
        quality,
        DEFAULT_EFFORT,
        ImageLimits::default(),
    )
}

/// Decodes `input_bytes` once and produces lossy WebP variants with an explicit libwebp effort (`0..=6`).
///
/// # Errors
///
/// Returns an [`ImageVariantError`] when validation, security limits, decoding, resizing, or encoding fails.
pub fn generate_webp_variants_with_effort(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
    effort: u8,
) -> Result<VariantBatch, ImageVariantError> {
    generate_webp_variants_with_limits(input_bytes, widths, quality, effort, ImageLimits::default())
}

/// Decodes `input_bytes` once under explicit [`ImageLimits`] and produces lossy WebP variants.
///
/// Security and performance properties:
/// - Inspects image header dimensions and enforces `max_source_pixels` BEFORE decoding to prevent decompression bombs.
/// - Decodes once into RGB8 for opaque screenshots (RGBA8 when alpha is present).
/// - Streams libwebp output directly into a pre-sized Rust `Vec<u8>` via a custom writer callback (zero extra copy).
/// - Uses direct YUV420 import (`use_argb = 0`) and `thread_level = 1` inside libwebp.
/// - Reuses a bounded 2-worker thread pool with warm thread-local `fast_image_resize::Resizer` buffers.
///
/// # Errors
///
/// Returns an [`ImageVariantError`] if input bytes are empty/corrupt, limits are exceeded,
/// widths/quality/effort are invalid, or resize/encoding fails.
pub fn generate_webp_variants_with_limits(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
    effort: u8,
    limits: ImageLimits,
) -> Result<VariantBatch, ImageVariantError> {
    validate_args(input_bytes, widths, quality, effort, limits)?;
    let source = Arc::new(decode_once(input_bytes, widths, limits)?);
    let (source_width, source_height) = source.dimensions();
    let variants = pool::render_all_parallel(source, widths, quality, effort, limits)?;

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
/// Returns an [`ImageVariantError`] when validation, limits, decoding, resizing, or encoding fails.
pub fn profile_webp_variants(
    input_bytes: &[u8],
    widths: &[u32],
    quality: u8,
    effort: u8,
) -> Result<(VariantBatch, StageProfile), ImageVariantError> {
    let limits = ImageLimits::default();
    validate_args(input_bytes, widths, quality, effort, limits)?;

    let total_started = Instant::now();
    let decode_started = Instant::now();
    let source = decode_once(input_bytes, widths, limits)?;
    let decode_ms = decode_started.elapsed().as_secs_f64() * 1000.0;
    let (source_width, source_height) = source.dimensions();
    validate_target_variants(source_width, source_height, widths, limits)?;

    let mut variants = Vec::with_capacity(widths.len());
    let mut timings = Vec::with_capacity(widths.len());

    for &target_width in widths {
        let (variant, timing) = render_variant(&source, target_width, quality, effort, limits)?;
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
    limits: ImageLimits,
) -> Result<(), ImageVariantError> {
    if input_bytes.is_empty() {
        return Err(ImageVariantError::EmptyInput);
    }

    limits.check_request(input_bytes, widths)?;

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

fn decode_once(
    input_bytes: &[u8],
    widths: &[u32],
    limits: ImageLimits,
) -> Result<DecodedPixels, ImageVariantError> {
    let effective_max_input_bytes = limits.effective_max_input_bytes();
    if input_bytes.len() > effective_max_input_bytes {
        return Err(ImageVariantError::LimitExceeded(format!(
            "input size {} bytes exceeds maximum {} bytes",
            input_bytes.len(),
            effective_max_input_bytes
        )));
    }

    let mut reader = ImageReader::new(Cursor::new(input_bytes))
        .with_guessed_format()
        .map_err(|error| ImageVariantError::Decode(error.to_string()))?;
    reader.limits(limits.to_codec_limits());

    // Inspect dimensions from the single decoder instance before allocating pixel buffers.
    let decoder = reader
        .into_decoder()
        .map_err(|error| ImageVariantError::Decode(error.to_string()))?;
    let (header_w, header_h) = decoder.dimensions();
    limits.check_dimensions(header_w, header_h)?;
    // Validate every target variant and aggregate output pixels from the header BEFORE decoding
    // pixel buffers so oversized upscale/multi-variant requests fail fast with zero pixel allocation.
    validate_target_variants(header_w, header_h, widths, limits)?;

    // The decoder's own buffer, plus a second buffer when the pixels are not already RGB8/RGBA8.
    let color = decoder.color_type();
    let conversion_bytes = match color {
        image::ColorType::Rgb8 | image::ColorType::Rgba8 => 0,
        other => {
            let channels: u64 = if other.has_alpha() { 4 } else { 3 };
            u64::from(header_w)
                .saturating_mul(u64::from(header_h))
                .saturating_mul(channels)
        }
    };
    limits.check_decode_budget(decoder.total_bytes(), conversion_bytes)?;

    let decoded = DynamicImage::from_decoder(decoder)
        .map_err(|error| ImageVariantError::Decode(error.to_string()))?;

    // Use `into_rgb8`/`into_rgba8` so RGB8/RGBA8 decodes move ownership with zero pixel copy.
    // Screenshots (macOS/Chrome/Playwright) are frequently saved as 32-bit RGBA8 with alpha == 255
    // on every pixel; compacting fully opaque RGBA8 in place to RGB8 cuts resize work by 25% and
    // lets libwebp skip lossless alpha plane compression without allocating a second pixel buffer.
    let source = if decoded.color().has_alpha() {
        let rgba = decoded.into_rgba8();
        let (width, height) = rgba.dimensions();
        let raw = rgba.into_raw();
        if is_fully_opaque_rgba(&raw) {
            DecodedPixels::Rgb {
                width,
                height,
                data: compact_rgba_to_rgb_in_place(raw),
            }
        } else {
            DecodedPixels::Rgba {
                width,
                height,
                data: raw,
            }
        }
    } else {
        let rgb = decoded.into_rgb8();
        let (width, height) = rgb.dimensions();
        DecodedPixels::Rgb {
            width,
            height,
            data: rgb.into_raw(),
        }
    };

    let (source_width, source_height) = source.dimensions();
    limits.check_dimensions(source_width, source_height)?;

    Ok(source)
}

/// Returns `true` when every pixel in an RGBA8 buffer has `alpha == 255`, scanning 4 pixels
/// (16 bytes) per step with bitwise AND so LLVM auto-vectorizes the check on SSE2/AVX2/NEON.
fn is_fully_opaque_rgba(rgba: &[u8]) -> bool {
    let (chunks, rem) = rgba.as_chunks::<16>();
    for c in chunks {
        if (c[3] & c[7] & c[11] & c[15]) != 255 {
            return false;
        }
    }
    rem.as_chunks::<4>().0.iter().all(|px| px[3] == 255)
}

/// Compacts a tightly packed RGBA8 buffer in place to RGB8 (25% smaller, zero extra allocation).
fn compact_rgba_to_rgb_in_place(mut rgba: Vec<u8>) -> Vec<u8> {
    let pixel_count = rgba.len() / 4;
    for i in 0..pixel_count {
        let src = i * 4;
        let dst = i * 3;
        rgba[dst] = rgba[src];
        rgba[dst + 1] = rgba[src + 1];
        rgba[dst + 2] = rgba[src + 2];
    }
    rgba.truncate(pixel_count * 3);
    rgba
}

/// Holds the thread's scratch buffer and shrinks it to [`MAX_RETAINED_SCRATCH_BYTES`] when dropped (RAII guard).
struct ScratchGuard<'a>(std::cell::RefMut<'a, Vec<u8>>);

impl Drop for ScratchGuard<'_> {
    fn drop(&mut self) {
        if self.0.capacity() > MAX_RETAINED_SCRATCH_BYTES {
            self.0.truncate(MAX_RETAINED_SCRATCH_BYTES);
            self.0.shrink_to_fit();
        }
    }
}

pub(crate) fn validate_target_variant(
    source_width: u32,
    source_height: u32,
    target_width: u32,
    limits: ImageLimits,
) -> Result<u32, ImageVariantError> {
    if source_width == 0 || source_height == 0 {
        return Err(ImageVariantError::Decode(
            "decoded image has zero width or height".to_owned(),
        ));
    }

    if target_width == 0 || target_width > MAX_DIMENSION {
        return Err(ImageVariantError::InvalidWidths(format!(
            "width {target_width} must be between 1 and {MAX_DIMENSION}"
        )));
    }

    // `proportional_height` clamps to MAX_DIMENSION; refuse a variant whose true height is larger instead of
    // allocating and encoding a distorted image.
    if u64::from(source_height).saturating_mul(u64::from(target_width))
        > u64::from(MAX_DIMENSION).saturating_mul(u64::from(source_width))
    {
        return Err(ImageVariantError::LimitExceeded(format!(
            "variant {target_width}px wide would be taller than {MAX_DIMENSION}px"
        )));
    }

    let target_height = proportional_height(source_width, source_height, target_width);
    let target_pixels = u64::from(target_width).saturating_mul(u64::from(target_height));
    let max_pixels = limits.effective_max_source_pixels();
    if target_pixels > max_pixels {
        return Err(ImageVariantError::LimitExceeded(format!(
            "variant {target_width}x{target_height} has {target_pixels} pixels, exceeding pixel limit {max_pixels}"
        )));
    }

    Ok(target_height)
}

/// Validates every requested target variant and rejects any batch whose aggregate `sum(target_pixels)`
/// exceeds `limits.effective_max_total_output_pixels()` BEFORE allocating or resizing any output buffer.
pub(crate) fn validate_target_variants(
    source_width: u32,
    source_height: u32,
    widths: &[u32],
    limits: ImageLimits,
) -> Result<u64, ImageVariantError> {
    let mut total_output_pixels: u64 = 0;
    let max_total = limits.effective_max_total_output_pixels();

    for &target_width in widths {
        let target_height =
            validate_target_variant(source_width, source_height, target_width, limits)?;
        let target_pixels = u64::from(target_width).saturating_mul(u64::from(target_height));
        total_output_pixels = total_output_pixels.saturating_add(target_pixels);
        if total_output_pixels > max_total {
            return Err(ImageVariantError::LimitExceeded(format!(
                "aggregate output variants require {total_output_pixels} pixels, exceeding aggregate output limit {max_total}"
            )));
        }
    }

    Ok(total_output_pixels)
}

/// Resets `THREAD_RESIZER`'s internal scratch buffers whenever their retained size exceeds
/// [`MAX_RETAINED_SCRATCH_BYTES`] on scope exit (RAII guard), preventing oversized intermediate
/// buffers (e.g. from large-source downscales to small target widths) from lingering on worker threads.
struct ResizerResetGuard;

impl Drop for ResizerResetGuard {
    fn drop(&mut self) {
        THREAD_RESIZER.with(|cell| {
            if let Ok(mut resizer) = cell.try_borrow_mut()
                && resizer.size_of_internal_buffers() > MAX_RETAINED_SCRATCH_BYTES
            {
                resizer.reset_internal_buffers();
            }
        });
    }
}

pub(crate) fn render_variant(
    source: &DecodedPixels,
    target_width: u32,
    quality: u8,
    effort: u8,
    limits: ImageLimits,
) -> Result<(WebpVariant, VariantStageTiming), ImageVariantError> {
    render_variant_with_mt(source, target_width, quality, effort, limits, true)
}

pub(crate) fn render_variant_with_mt(
    source: &DecodedPixels,
    target_width: u32,
    quality: u8,
    effort: u8,
    limits: ImageLimits,
    allow_libwebp_mt: bool,
) -> Result<(WebpVariant, VariantStageTiming), ImageVariantError> {
    let (source_width, source_height) = source.dimensions();
    let target_height = validate_target_variant(source_width, source_height, target_width, limits)?;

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
                allow_libwebp_mt,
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
            let needed_bytes = (target_width as usize)
                .checked_mul(target_height as usize)
                .and_then(|px| px.checked_mul(source.pixel_type().size()))
                .ok_or_else(|| ImageVariantError::Resize {
                    width: target_width,
                    height: target_height,
                    reason: "target pixel buffer size overflow".to_owned(),
                })?;

            // Reuse a per-thread scratch buffer to eliminate per-call multi-MiB mmap/page-fault overhead.
            THREAD_SCRATCH.with(|scratch_cell| {
                // Both guards shrink/reset buffers on every exit, also after a resize or encode error.
                let mut guard = ScratchGuard(scratch_cell.borrow_mut());
                let _resizer_guard = ResizerResetGuard;
                let scratch = &mut *guard.0;
                if scratch.len() < needed_bytes {
                    let additional = needed_bytes.saturating_sub(scratch.len());
                    scratch
                    .try_reserve_exact(additional)
                    .map_err(|_| ImageVariantError::Resize {
                        width: target_width,
                        height: target_height,
                        reason: format!(
                            "failed to reserve {needed_bytes} bytes for target pixel scratch buffer"
                        ),
                    })?;
                    scratch.resize(needed_bytes, 0);
                }

                let mut dst = Image::from_slice_u8(
                    target_width,
                    target_height,
                    &mut scratch[..needed_bytes],
                    source.pixel_type(),
                )
                .map_err(|error| ImageVariantError::Resize {
                    width: target_width,
                    height: target_height,
                    reason: error.to_string(),
                })?;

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
                    &scratch[..needed_bytes],
                    source.has_alpha(),
                    target_width,
                    target_height,
                    quality,
                    effort,
                    allow_libwebp_mt,
                )?;
                let encode_ms = encode_started.elapsed().as_secs_f64() * 1000.0;

                Ok::<(f64, f64, Vec<u8>), ImageVariantError>((resize_ms, encode_ms, bytes))
            })?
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

/// Custom libwebp writer callback that appends encoded chunks directly into a pre-sized Rust `Vec<u8>`,
/// avoiding `WebPMemoryWriter` C reallocations and a second `memcpy` into Rust memory.
unsafe extern "C" fn vec_webp_writer(
    data: *const u8,
    data_size: usize,
    picture: *const WebPPicture,
) -> core::ffi::c_int {
    if data.is_null() || picture.is_null() {
        return 0;
    }

    let custom_ptr = unsafe { (*picture).custom_ptr };
    if custom_ptr.is_null() {
        return 0;
    }

    let output = unsafe { &mut *custom_ptr.cast::<Vec<u8>>() };
    let chunk = unsafe { slice::from_raw_parts(data, data_size) };
    if output.try_reserve(data_size).is_err() {
        return 0;
    }
    output.extend_from_slice(chunk);
    1
}

/// Encodes RGB or RGBA pixels directly into lossy YUV420 WebP via `libwebp-sys`.
fn encode_webp_yuv(
    pixels: &[u8],
    has_alpha: bool,
    width: u32,
    height: u32,
    quality: u8,
    effort: u8,
    allow_libwebp_mt: bool,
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
    let pixel_count = (width as usize).saturating_mul(height as usize);
    config.lossless = 0;
    config.quality = f32::from(quality);
    config.method = i32::from(effort);
    config.alpha_compression = 1;
    config.thread_level = i32::from(allow_libwebp_mt && pixel_count >= LIBWEBP_MT_PIXEL_THRESHOLD);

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

    // Reserve an estimated output size (~1 byte per 12 pixels, at least 16 KiB) fallibly via try_reserve.
    let estimated_bytes = ((width as usize).saturating_mul(height as usize) / 12).max(16 * 1024);
    let mut output = Vec::<u8>::new();
    output
        .try_reserve(estimated_bytes)
        .map_err(|_| ImageVariantError::Encode {
            width,
            height,
            reason: format!("failed to reserve {estimated_bytes} bytes for WebP output buffer"),
        })?;

    picture.0.writer = Some(vec_webp_writer);
    picture.0.custom_ptr = (&raw mut output).cast();

    let ok = unsafe { WebPEncode(&raw const config, &raw mut picture.0) };
    if ok == 0 || output.len() < 12 {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: format!("libwebp encode failed (code {:?})", picture.0.error_code),
        });
    }

    if &output[0..4] != b"RIFF" || &output[8..12] != b"WEBP" {
        return Err(ImageVariantError::Encode {
            width,
            height,
            reason: "libwebp produced an invalid WebP header".to_owned(),
        });
    }

    Ok(output)
}

#[cfg(test)]
mod tests {
    use std::io::Cursor;

    use image::{ImageFormat, Rgb, RgbImage, Rgba, RgbaImage};

    use super::*;

    fn png_of(image: &DynamicImage) -> Vec<u8> {
        let mut bytes = Vec::new();
        image
            .write_to(&mut Cursor::new(&mut bytes), ImageFormat::Png)
            .expect("png");
        bytes
    }

    fn scratch_capacity() -> usize {
        THREAD_SCRATCH.with(|cell| cell.borrow().capacity())
    }

    fn rgb_source(width: u32, height: u32) -> DecodedPixels {
        DecodedPixels::Rgb {
            width,
            height,
            data: vec![128; width as usize * height as usize * 3],
        }
    }

    #[test]
    fn hardening_16_bit_image_over_the_alloc_budget_is_refused_before_decode() {
        // 2500x2500 px: within the pixel limit, but 16-bit RGBA needs 50 MB plus 25 MB for the 8-bit copy,
        // over the 58.5 MB budget (4 bytes/px + 32 MiB).
        let limits = ImageLimits {
            max_source_pixels: 6_250_000,
            ..ImageLimits::default()
        };
        let wide = DynamicImage::ImageRgba16(image::ImageBuffer::new(2500, 2500));
        let error = generate_webp_variants_with_limits(&png_of(&wide), &[64], 80, 0, limits)
            .expect_err("a 16-bit image over the budget must be refused");
        assert!(
            matches!(error, ImageVariantError::LimitExceeded(ref m) if m.contains("allocation limit")),
            "{error}"
        );

        let narrow = DynamicImage::ImageRgba8(RgbaImage::new(2500, 2500));
        generate_webp_variants_with_limits(&png_of(&narrow), &[64], 80, 0, limits)
            .expect("the same size as 8-bit RGBA fits the budget");
    }

    #[test]
    fn hardening_source_dimension_follows_the_libwebp_limit() {
        let too_tall = DynamicImage::ImageRgb8(RgbImage::new(1, 16_384));
        let error = generate_webp_variants(&png_of(&too_tall), &[1], 80)
            .expect_err("16384 px is over libwebp's limit");
        // The codec's own size limit (set from ImageLimits) refuses it before any pixels are decoded.
        assert!(error.to_string().contains("size exceeds limit"), "{error}");

        let tallest = DynamicImage::ImageRgb8(RgbImage::new(1, 16_383));
        generate_webp_variants(&png_of(&tallest), &[1], 80).expect("16383 px encodes");
    }

    #[test]
    fn hardening_variant_taller_than_the_limit_is_refused_before_allocation() {
        let before = scratch_capacity();
        let error = render_variant(
            &rgb_source(100, 16_000),
            1536,
            80,
            0,
            ImageLimits::default(),
        )
        .expect_err("the variant would be 245760 px tall");
        assert!(
            matches!(error, ImageVariantError::LimitExceeded(_)),
            "{error}"
        );
        assert_eq!(
            scratch_capacity(),
            before,
            "no scratch buffer for a refused variant"
        );
    }

    #[test]
    fn hardening_upscaling_pixel_bomb_is_refused_before_allocation() {
        // 100x100 -> 16383x16383 would be 268.4 MP (~805 MB RGB / > 1 GB RGBA + encoder), well over 40 MP.
        let before = scratch_capacity();
        let error = render_variant(
            &rgb_source(100, 100),
            MAX_DIMENSION,
            80,
            0,
            ImageLimits::default(),
        )
        .expect_err("upscaling beyond max_source_pixels must be refused");
        assert!(
            matches!(error, ImageVariantError::LimitExceeded(ref msg) if msg.contains("pixel limit")),
            "{error}"
        );
        assert_eq!(
            scratch_capacity(),
            before,
            "no scratch buffer for an upscaling bomb"
        );
    }

    #[test]
    fn hardening_scratch_buffer_shrinks_after_an_encode_error() {
        // 2400x2400 RGB needs 17.3 MB of scratch, over the 16 MiB kept; effort 7 makes libwebp refuse the config
        // after the resize.
        let error = render_variant(&rgb_source(3000, 3000), 2400, 80, 7, ImageLimits::default())
            .expect_err("libwebp refuses effort 7");
        assert!(matches!(error, ImageVariantError::Encode { .. }), "{error}");
        assert!(
            scratch_capacity() <= MAX_RETAINED_SCRATCH_BYTES,
            "scratch kept {} bytes after the error",
            scratch_capacity()
        );
    }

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

        let tight_limits = ImageLimits {
            max_source_pixels: 100,
            ..ImageLimits::default()
        };
        assert!(matches!(
            generate_webp_variants_with_limits(&png, &[160], 80, 4, tight_limits),
            Err(ImageVariantError::LimitExceeded(_))
        ));
    }

    fn rgba_source(width: u32, height: u32) -> DecodedPixels {
        DecodedPixels::Rgba {
            width,
            height,
            data: vec![128; width as usize * height as usize * 4],
        }
    }

    fn resizer_buffer_bytes() -> usize {
        THREAD_RESIZER.with(|cell| cell.borrow().size_of_internal_buffers())
    }

    #[test]
    fn v0110_large_source_downscale_resets_thread_resizer_internal_buffers() {
        let resize_options =
            ResizeOptions::new().resize_alg(ResizeAlg::Convolution(FilterType::CatmullRom));

        // 1. Large RGBA source (3000x3000 = 36 MB premultiplied-alpha buffer) downscaled to tiny 64x64
        //    (target needed_bytes = 16 KiB << 16 MiB). Confirm non-tautologically that fast_image_resize
        //    itself retains > MAX_RETAINED_SCRATCH_BYTES without reset, then confirm render_variant resets it.
        let large_rgba = rgba_source(3000, 3000);
        {
            let mut probe = Resizer::new();
            let src = ImageRef::new(3000, 3000, large_rgba.raw(), PixelType::U8x4).expect("src");
            let mut dst = Image::new(64, 64, PixelType::U8x4);
            probe
                .resize(&src, &mut dst, Some(&resize_options))
                .expect("probe rgba resize");
            assert!(
                probe.size_of_internal_buffers() > MAX_RETAINED_SCRATCH_BYTES,
                "expected RGBA downscale to allocate > 16 MiB internal resizer buffers, got {}",
                probe.size_of_internal_buffers()
            );
        }

        render_variant(&large_rgba, 64, 80, 0, ImageLimits::default())
            .expect("RGBA downscale should succeed");
        assert_eq!(
            resizer_buffer_bytes(),
            0,
            "THREAD_RESIZER must reset oversized RGBA internal buffers on exit"
        );

        // 2. Large RGB source (4000x6000) downscaled to 1200x1800 (target needed_bytes = 6.48 MB << 16 MiB,
        //    but intermediate horizontal-pass buffer 1200x6000x3 > 16 MiB).
        let large_rgb = rgb_source(4000, 6000);
        {
            let mut probe = Resizer::new();
            let src = ImageRef::new(4000, 6000, large_rgb.raw(), PixelType::U8x3).expect("src");
            let mut dst = Image::new(1200, 1800, PixelType::U8x3);
            probe
                .resize(&src, &mut dst, Some(&resize_options))
                .expect("probe rgb resize");
            assert!(
                probe.size_of_internal_buffers() > MAX_RETAINED_SCRATCH_BYTES,
                "expected RGB downscale to allocate > 16 MiB internal resizer buffers, got {}",
                probe.size_of_internal_buffers()
            );
        }

        render_variant(&large_rgb, 1200, 80, 0, ImageLimits::default())
            .expect("RGB downscale should succeed");
        assert_eq!(
            resizer_buffer_bytes(),
            0,
            "THREAD_RESIZER must reset oversized RGB internal buffers on exit"
        );
    }

    fn png_with_corrupt_idat(width: u32, height: u32) -> Vec<u8> {
        let mut png = Vec::new();
        png.extend_from_slice(&[137, 80, 78, 71, 13, 10, 26, 10]); // PNG signature

        // Valid IHDR chunk so header parsing succeeds with (width, height), RGB8.
        let mut ihdr = Vec::with_capacity(13);
        ihdr.extend_from_slice(&width.to_be_bytes());
        ihdr.extend_from_slice(&height.to_be_bytes());
        ihdr.push(8); // bit depth
        ihdr.push(2); // color type: truecolor RGB
        ihdr.push(0); // compression
        ihdr.push(0); // filter
        ihdr.push(0); // interlace
        let crc = crc32_png(b"IHDR", &ihdr);
        png.extend_from_slice(&(ihdr.len() as u32).to_be_bytes());
        png.extend_from_slice(b"IHDR");
        png.extend_from_slice(&ihdr);
        png.extend_from_slice(&crc.to_be_bytes());

        // Corrupt IDAT chunk: if DynamicImage::from_decoder() runs, it MUST fail with Decode error.
        let bad_idat = [0xDE, 0xAD, 0xBE, 0xEF];
        let idat_crc = crc32_png(b"IDAT", &bad_idat);
        png.extend_from_slice(&(bad_idat.len() as u32).to_be_bytes());
        png.extend_from_slice(b"IDAT");
        png.extend_from_slice(&bad_idat);
        png.extend_from_slice(&idat_crc.to_be_bytes());

        let iend_crc = crc32_png(b"IEND", &[]);
        png.extend_from_slice(&0u32.to_be_bytes());
        png.extend_from_slice(b"IEND");
        png.extend_from_slice(&iend_crc.to_be_bytes());

        png
    }

    fn crc32_png(chunk_type: &[u8; 4], data: &[u8]) -> u32 {
        let mut crc: u32 = 0xFFFF_FFFF;
        for &byte in chunk_type.iter().chain(data.iter()) {
            crc ^= u32::from(byte);
            for _ in 0..8 {
                if (crc & 1) != 0 {
                    crc = (crc >> 1) ^ 0xEDB8_8320;
                } else {
                    crc >>= 1;
                }
            }
        }
        !crc
    }

    #[test]
    fn v0120_rejects_oversized_target_and_aggregate_output_pixels_before_decode() {
        let corrupt_100x100 = png_with_corrupt_idat(100, 100);
        let limits = ImageLimits {
            max_source_pixels: 50_000,
            max_total_output_pixels: 60_000,
            ..ImageLimits::default()
        };

        // Non-tautological baseline: an in-budget target width reaches DynamicImage::from_decoder()
        // and fails with Decode on the corrupt IDAT payload.
        let baseline = generate_webp_variants_with_limits(&corrupt_100x100, &[50], 80, 0, limits);
        assert!(
            matches!(baseline, Err(ImageVariantError::Decode(_))),
            "in-budget request should proceed to decode and fail on corrupt IDAT, got: {baseline:?}"
        );

        // Single target exceeding max_source_pixels (300x300 = 90_000 > 50_000) MUST fail with
        // LimitExceeded BEFORE DynamicImage::from_decoder() runs.
        let single_over =
            generate_webp_variants_with_limits(&corrupt_100x100, &[300], 80, 0, limits);
        assert!(
            matches!(single_over, Err(ImageVariantError::LimitExceeded(_))),
            "single oversized target must fail pre-decode with LimitExceeded, got: {single_over:?}"
        );

        // Multi-variant batch where each target is <= 50_000 (200x200 = 40_000, 180x180 = 32_400)
        // but aggregate (72_400 > 60_000) exceeds max_total_output_pixels MUST fail pre-decode.
        let agg_over =
            generate_webp_variants_with_limits(&corrupt_100x100, &[200, 180], 80, 0, limits);
        assert!(
            matches!(agg_over, Err(ImageVariantError::LimitExceeded(_))),
            "aggregate oversized batch must fail pre-decode with LimitExceeded, got: {agg_over:?}"
        );

        // Extreme portrait aspect ratio (10x1000): target width 200 implies 20_000px height (> MAX_DIMENSION)
        // MUST fail pre-decode in both generate_webp_variants_with_limits and profile_webp_variants.
        let corrupt_tall = png_with_corrupt_idat(10, 1000);
        let tall_err = generate_webp_variants_with_limits(
            &corrupt_tall,
            &[200],
            80,
            0,
            ImageLimits::default(),
        );
        assert!(
            matches!(tall_err, Err(ImageVariantError::LimitExceeded(_))),
            "tall variant exceeding MAX_DIMENSION must fail pre-decode, got: {tall_err:?}"
        );

        let profile_err = profile_webp_variants(&corrupt_tall, &[200], 80, 0);
        assert!(
            matches!(profile_err, Err(ImageVariantError::LimitExceeded(_))),
            "profile_webp_variants must also fail pre-decode with LimitExceeded, got: {profile_err:?}"
        );
    }

    #[test]
    fn v0140_compacts_opaque_rgba8_to_rgb8_and_clamps_effective_limits() {
        // Perf-4: Fully opaque RGBA8 PNG compacts in place to Rgb8 without extra allocation,
        // while semi-transparent RGBA8 stays Rgba8 and preserves alpha.
        let mut opaque_img = RgbaImage::new(64, 36);
        for (x, y, px) in opaque_img.enumerate_pixels_mut() {
            *px = Rgba([(x * 3) as u8, (y * 5) as u8, ((x + y) * 2) as u8, 255]);
        }
        let mut opaque_png = Vec::new();
        DynamicImage::ImageRgba8(opaque_img)
            .write_to(&mut Cursor::new(&mut opaque_png), ImageFormat::Png)
            .expect("encode opaque RGBA PNG");

        let decoded_opaque =
            decode_once(&opaque_png, &[32], ImageLimits::default()).expect("decode opaque RGBA");
        assert!(
            !decoded_opaque.has_alpha(),
            "fully opaque RGBA8 PNG should compact to Rgb8 fast path"
        );
        assert_eq!(decoded_opaque.raw().len(), 64 * 36 * 3);

        let batch = generate_webp_variants_with_effort(&opaque_png, &[32], 80, 2)
            .expect("encode opaque compacted variants");
        assert_eq!(batch.variants.len(), 1);
        assert_eq!(batch.variants[0].width, 32);

        let mut semi_img = RgbaImage::new(64, 36);
        for (x, y, px) in semi_img.enumerate_pixels_mut() {
            let a = if x == 63 && y == 35 { 128 } else { 255 };
            *px = Rgba([(x * 3) as u8, (y * 5) as u8, ((x + y) * 2) as u8, a]);
        }
        let mut semi_png = Vec::new();
        DynamicImage::ImageRgba8(semi_img)
            .write_to(&mut Cursor::new(&mut semi_png), ImageFormat::Png)
            .expect("encode semi-transparent RGBA PNG");

        let decoded_semi =
            decode_once(&semi_png, &[32], ImageLimits::default()).expect("decode semi RGBA");
        assert!(
            decoded_semi.has_alpha(),
            "semi-transparent RGBA8 PNG must retain alpha channel"
        );
        assert_eq!(decoded_semi.raw().len(), 64 * 36 * 4);

        // F7: Extreme ImageLimits values clamp consistently via effective getters.
        let extreme = ImageLimits {
            max_input_bytes: usize::MAX,
            max_source_width: u32::MAX,
            max_source_height: u32::MAX,
            max_source_pixels: u64::MAX,
            max_variants: usize::MAX,
            max_total_output_pixels: u64::MAX,
        };
        assert_eq!(extreme.effective_max_input_bytes(), MAX_ALLOWED_INPUT_BYTES);
        assert_eq!(extreme.effective_max_source_width(), MAX_DIMENSION);
        assert_eq!(extreme.effective_max_source_height(), MAX_DIMENSION);
        assert_eq!(
            extreme.effective_max_source_pixels(),
            MAX_SOURCE_PIXELS_LIMIT
        );
        assert_eq!(extreme.effective_max_variants(), MAX_ALLOWED_VARIANTS);
        assert_eq!(
            extreme.effective_max_total_output_pixels(),
            MAX_TOTAL_OUTPUT_PIXELS_LIMIT
        );
        assert!(extreme.check_dimensions(MAX_DIMENSION + 1, 10).is_err());
        assert!(extreme.check_dimensions(10, MAX_DIMENSION + 1).is_err());

        let zeroed = ImageLimits {
            max_input_bytes: 0,
            max_source_width: 0,
            max_source_height: 0,
            max_source_pixels: 0,
            max_variants: 0,
            max_total_output_pixels: 0,
        };
        assert_eq!(zeroed.effective_max_input_bytes(), 0);
        assert_eq!(zeroed.effective_max_source_width(), 0);
        assert_eq!(zeroed.effective_max_source_height(), 0);
        assert_eq!(zeroed.effective_max_source_pixels(), 0);
        assert_eq!(zeroed.effective_max_variants(), 0);
        assert_eq!(zeroed.effective_max_total_output_pixels(), 0);
    }

    #[test]
    fn v0150_enforces_clamped_max_input_bytes_before_decode() {
        assert_eq!(clamp_max_input_bytes_limit(0), 1);
        assert_eq!(clamp_max_input_bytes_limit(1024), 1024);
        assert_eq!(
            clamp_max_input_bytes_limit(usize::MAX),
            MAX_ALLOWED_INPUT_BYTES
        );

        let limits = ImageLimits {
            max_input_bytes: 64,
            ..ImageLimits::default()
        };
        let oversized_garbage = vec![0xFFu8; 65];

        // Public API rejects oversized input with LimitExceeded BEFORE touching the image decoder.
        let err = generate_webp_variants_with_limits(&oversized_garbage, &[32], 80, 4, limits)
            .expect_err("oversized input must fail with LimitExceeded");
        assert!(
            matches!(err, ImageVariantError::LimitExceeded(_)),
            "expected LimitExceeded before decode, got {err:?}"
        );

        // Defense-in-depth: decode_once also enforces effective_max_input_bytes directly.
        let decode_err = decode_once(&oversized_garbage, &[32], limits)
            .err()
            .expect("decode_once must reject oversized input");
        assert!(
            matches!(decode_err, ImageVariantError::LimitExceeded(_)),
            "expected LimitExceeded in decode_once, got {decode_err:?}"
        );
    }
}
