//! Persistent bounded worker pool that keeps per-thread `fast_image_resize::Resizer` buffers warm
//! across repeated PHP extension calls without creating OS threads on every invocation.

use std::sync::{Arc, Mutex, OnceLock, mpsc};
use std::thread;

use crate::{DecodedPixels, ImageVariantError, WebpVariant, render_variant};

/// Fixed helper worker count per process (2 helpers + calling thread = 3 concurrent variants).
const HELPER_WORKERS: usize = 2;

struct VariantTask {
    source: Arc<DecodedPixels>,
    target_width: u32,
    quality: u8,
    effort: u8,
    reply: mpsc::SyncSender<Result<WebpVariant, ImageVariantError>>,
}

struct VariantPool {
    sender: mpsc::Sender<VariantTask>,
}

impl VariantPool {
    fn global() -> &'static Self {
        static POOL: OnceLock<VariantPool> = OnceLock::new();
        POOL.get_or_init(Self::new)
    }

    fn new() -> Self {
        let (sender, receiver) = mpsc::channel::<VariantTask>();
        let shared_rx = Arc::new(Mutex::new(receiver));

        for worker_idx in 0..HELPER_WORKERS {
            let rx = Arc::clone(&shared_rx);
            let _ = thread::Builder::new()
                .name(format!("bridge-webp-{worker_idx}"))
                .spawn(move || {
                    loop {
                        let task = {
                            let Ok(guard) = rx.lock() else {
                                break;
                            };
                            guard.recv()
                        };

                        let Ok(task) = task else {
                            break;
                        };

                        let outcome = render_variant(
                            &task.source,
                            task.target_width,
                            task.quality,
                            task.effort,
                        )
                        .map(|(variant, _)| variant);

                        let _ = task.reply.send(outcome);
                    }
                });
        }

        Self { sender }
    }

    fn submit(
        &self,
        source: Arc<DecodedPixels>,
        target_width: u32,
        quality: u8,
        effort: u8,
    ) -> Result<mpsc::Receiver<Result<WebpVariant, ImageVariantError>>, ImageVariantError> {
        let (reply_tx, reply_rx) = mpsc::sync_channel(1);
        self.sender
            .send(VariantTask {
                source,
                target_width,
                quality,
                effort,
                reply: reply_tx,
            })
            .map_err(|_| ImageVariantError::Encode {
                width: target_width,
                height: 0,
                reason: "variant worker pool shut down unexpectedly".to_owned(),
            })?;

        Ok(reply_rx)
    }
}

/// Renders every requested width using the persistent helper pool + calling thread, preserving order.
pub(crate) fn render_all_parallel(
    source: Arc<DecodedPixels>,
    widths: &[u32],
    quality: u8,
    effort: u8,
) -> Result<Vec<WebpVariant>, ImageVariantError> {
    if widths.len() == 1 {
        return Ok(vec![render_variant(&source, widths[0], quality, effort)?.0]);
    }

    let largest_idx = widths
        .iter()
        .enumerate()
        .max_by_key(|(_, w)| *w)
        .map_or(0, |(idx, _)| idx);

    let pool = VariantPool::global();
    let mut pending = Vec::with_capacity(widths.len() - 1);

    for (idx, &target_width) in widths.iter().enumerate() {
        if idx == largest_idx {
            continue;
        }
        let rx = pool.submit(Arc::clone(&source), target_width, quality, effort)?;
        pending.push((idx, target_width, rx));
    }

    // Run the largest target width directly on the calling thread while helpers process smaller ones.
    let largest = render_variant(&source, widths[largest_idx], quality, effort)?.0;

    let mut ordered: Vec<Option<WebpVariant>> = vec![None; widths.len()];
    ordered[largest_idx] = Some(largest);

    for (idx, target_width, rx) in pending {
        let variant = rx.recv().map_err(|_| ImageVariantError::Encode {
            width: target_width,
            height: 0,
            reason: "variant worker dropped reply channel".to_owned(),
        })??;
        ordered[idx] = Some(variant);
    }

    Ok(ordered
        .into_iter()
        .map(|slot| slot.expect("every variant slot is populated"))
        .collect())
}

#[cfg(test)]
mod tests;
