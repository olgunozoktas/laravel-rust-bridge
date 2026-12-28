//! Unit tests of the persistent fork-safe variant pool: output order, single-width path,
//! pre-validation before dispatch, panic isolation, PID-change reinitialization, and error recovery.

use std::sync::Arc;

use super::*;
use crate::{DecodedPixels, ImageLimits, ImageVariantError, MAX_DIMENSION};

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
    let variants =
        render_all_parallel(rgb_source(200, 100), &widths, 80, 0, ImageLimits::default())
            .expect("variants");

    let got: Vec<(u32, u32)> = variants.iter().map(|v| (v.width, v.height)).collect();
    assert_eq!(got, vec![(48, 24), (160, 80), (16, 8), (96, 48), (32, 16)]);
    for variant in &variants {
        assert_eq!(&variant.bytes[0..4], b"RIFF");
    }
}

#[test]
fn renders_one_width_on_the_calling_thread() {
    let variants = render_all_parallel(rgb_source(64, 64), &[32], 80, 0, ImageLimits::default())
        .expect("one variant");
    assert_eq!(variants.len(), 1);
    assert_eq!((variants[0].width, variants[0].height), (32, 32));
}

#[test]
fn an_error_returns_without_a_hang_and_the_pool_keeps_working() {
    // 1536 px wide from a 100x16000 source is 245760 px tall: rejected during pre-validation before dispatch.
    let error = render_all_parallel(
        rgb_source(100, 16_000),
        &[1536, 8, 4],
        80,
        0,
        ImageLimits::default(),
    )
    .expect_err("the tallest variant is over the limit");
    assert!(
        matches!(error, ImageVariantError::LimitExceeded(_)),
        "{error}"
    );

    // Upscaling pixel bomb (100x100 -> 16383x16383) is also refused before dispatch.
    let upscale_err = render_all_parallel(
        rgb_source(100, 100),
        &[64, MAX_DIMENSION],
        80,
        0,
        ImageLimits::default(),
    )
    .expect_err("upscaling bomb must be refused");
    assert!(
        matches!(upscale_err, ImageVariantError::LimitExceeded(_)),
        "{upscale_err}"
    );

    let variants = render_all_parallel(
        rgb_source(40, 20),
        &[20, 10, 8],
        80,
        0,
        ImageLimits::default(),
    )
    .expect("pool alive");
    assert_eq!(variants.len(), 3);
}

#[test]
fn run_task_isolated_catches_panics_and_returns_encode_error() {
    let error = run_task_isolated(768, || {
        panic!("simulated worker panic");
    })
    .expect_err("panic must convert to Encode error");
    assert!(
        matches!(error, ImageVariantError::Encode { width: 768, .. }),
        "{error}"
    );
}

#[test]
fn pool_reinitializes_cleanly_when_pid_changes_after_fork() {
    let real_pid = std::process::id();
    let p1 = VariantPool::for_pid(real_pid).expect("initial pool");
    assert!(p1.worker_count > 0);
    let p2 = VariantPool::for_pid(real_pid).expect("same-pid reuse");
    assert!(Arc::ptr_eq(&p1, &p2));

    let simulated_child_pid = real_pid.wrapping_add(10_000);
    let child_pool = VariantPool::for_pid(simulated_child_pid).expect("post-fork fresh pool");
    assert!(!Arc::ptr_eq(&p1, &child_pool));

    // Restore current process pool and verify work still succeeds.
    let restored = VariantPool::for_pid(real_pid).expect("restored pool");
    assert!(!Arc::ptr_eq(&child_pool, &restored));
    let variants =
        render_all_parallel(rgb_source(64, 32), &[32, 16], 80, 0, ImageLimits::default())
            .expect("work after reinit");
    assert_eq!(variants.len(), 2);
}

#[test]
fn render_all_inline_produces_matching_variants() {
    let variants = render_all_inline(
        &rgb_source(64, 32),
        &[48, 24],
        80,
        0,
        ImageLimits::default(),
    )
    .expect("inline fallback");
    assert_eq!(variants.len(), 2);
    assert_eq!((variants[0].width, variants[0].height), (48, 24));
    assert_eq!((variants[1].width, variants[1].height), (24, 12));
}

#[test]
fn v060_bounded_channel_handles_burst_above_capacity_and_drains_on_drop() {
    // 10 distinct widths exceed QUEUE_CAPACITY (4), exercising TrySendError::Full inline fallback.
    let widths = [16, 20, 24, 28, 32, 36, 40, 44, 48, 52];
    let source = rgb_source(64, 32);
    let variants = render_all_parallel(Arc::clone(&source), &widths, 80, 0, ImageLimits::default())
        .expect("burst above queue capacity should succeed");
    assert_eq!(variants.len(), widths.len());
    for (variant, &expected_w) in variants.iter().zip(widths.iter()) {
        assert_eq!(variant.width, expected_w);
    }
    // Zero orphaned worker references to DecodedPixels after return.
    assert_eq!(Arc::strong_count(&source), 1);

    // PendingDrainGuard cancels and drains submitted tasks on drop so strong_count returns to 1.
    let pool = VariantPool::for_current_process().expect("pool");
    let cancel = Arc::new(AtomicBool::new(false));
    {
        let mut guard = PendingDrainGuard {
            cancel: Arc::clone(&cancel),
            pending: Vec::new(),
        };
        if let Ok(rx) = pool.submit(
            Arc::clone(&source),
            32,
            80,
            0,
            ImageLimits::default(),
            Arc::clone(&cancel),
        ) {
            guard.pending.push((0, 32, rx));
        }
        // Dropping guard without consuming pending must set cancel=true and drain rx.
    }
    assert!(cancel.load(Ordering::Acquire));
    assert_eq!(Arc::strong_count(&source), 1);

    // clamp_dimension_limit and to_codec_limits enforce MAX_DIMENSION ceiling even when struct fields exceed it.
    assert_eq!(
        crate::clamp_dimension_limit(99_999, MAX_DIMENSION),
        MAX_DIMENSION
    );
    let oversized_limits = ImageLimits {
        max_source_width: 50_000,
        max_source_height: 50_000,
        ..ImageLimits::default()
    };
    let codec = oversized_limits.to_codec_limits();
    assert_eq!(codec.max_image_width, Some(MAX_DIMENSION));
    assert_eq!(codec.max_image_height, Some(MAX_DIMENSION));
}
