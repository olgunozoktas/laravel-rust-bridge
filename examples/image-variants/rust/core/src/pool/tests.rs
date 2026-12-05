//! Unit tests of the persistent variant pool: output order, the single-width path and recovery after an error.

use std::sync::Arc;

use super::*;
use crate::{DecodedPixels, ImageVariantError};

fn rgb_source(width: u32, height: u32) -> Arc<DecodedPixels> {
    Arc::new(DecodedPixels::Rgb {
        width,
        height,
        data: vec![90; width as usize * height as usize * 3],
    })
}

#[test]
fn returns_variants_in_the_requested_order_when_the_largest_width_is_in_the_middle() {
    let widths = [48, 160, 16, 96, 32];
    let variants = render_all_parallel(rgb_source(200, 100), &widths, 80, 0).expect("variants");

    let got: Vec<(u32, u32)> = variants.iter().map(|v| (v.width, v.height)).collect();
    assert_eq!(got, vec![(48, 24), (160, 80), (16, 8), (96, 48), (32, 16)]);
    for variant in &variants {
        assert_eq!(&variant.bytes[0..4], b"RIFF");
    }
}

#[test]
fn renders_one_width_on_the_calling_thread() {
    let variants = render_all_parallel(rgb_source(64, 64), &[32], 80, 0).expect("one variant");
    assert_eq!(variants.len(), 1);
    assert_eq!((variants[0].width, variants[0].height), (32, 32));
}

#[test]
fn an_error_returns_without_a_hang_and_the_pool_keeps_working() {
    // 1536 px wide from a 100x16000 source is 245760 px tall: over the limit, refused on the calling thread.
    let error = render_all_parallel(rgb_source(100, 16_000), &[1536, 8, 4], 80, 0)
        .expect_err("the tallest variant is over the limit");
    assert!(
        matches!(error, ImageVariantError::LimitExceeded(_)),
        "{error}"
    );

    let variants =
        render_all_parallel(rgb_source(40, 20), &[20, 10, 8], 80, 0).expect("pool alive");
    assert_eq!(variants.len(), 3);
}
