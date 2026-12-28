//! Persistent bounded worker pool that keeps per-thread `fast_image_resize::Resizer` buffers warm
//! across repeated PHP extension calls without creating OS threads on every invocation.
//!
//! Hardened for POSIX `fork()` (PHP-FPM / Laravel Horizon workers): the pool is keyed by
//! `std::process::id()` so child processes transparently initialize a fresh worker pool rather
//! than sending tasks into dead post-fork channels. Worker executions are wrapped in
//! `std::panic::catch_unwind` and fall back cleanly to inline execution if thread spawn fails.

use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::{Arc, Mutex, mpsc};
use std::thread;

use crate::{
    DecodedPixels, ImageLimits, ImageVariantError, WebpVariant, render_variant,
    validate_target_variant,
};

/// Fixed helper worker count per process (2 helpers + calling thread = 3 concurrent variants).
const HELPER_WORKERS: usize = 2;

/// Process-scoped pool keyed by POSIX PID so `fork()` never reuses a dead parent pool.
static POOL_STATE: Mutex<Option<(u32, Arc<VariantPool>)>> = Mutex::new(None);

struct VariantTask {
    source: Arc<DecodedPixels>,
    target_width: u32,
    quality: u8,
    effort: u8,
    limits: ImageLimits,
    reply: mpsc::SyncSender<Result<WebpVariant, ImageVariantError>>,
}

struct VariantPool {
    sender: mpsc::Sender<VariantTask>,
    #[cfg(test)]
    worker_count: usize,
}

impl VariantPool {
    fn for_current_process() -> Option<Arc<Self>> {
        Self::for_pid(std::process::id())
    }

    fn for_pid(pid: u32) -> Option<Arc<Self>> {
        let mut guard = POOL_STATE
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner);

        if let Some((stored_pid, pool)) = guard.as_ref()
            && *stored_pid == pid
        {
            return Some(Arc::clone(pool));
        }

        // First call or post-fork child with a new PID: build fresh workers for this process.
        match Self::try_new() {
            Some(pool) => {
                let shared = Arc::new(pool);
                *guard = Some((pid, Arc::clone(&shared)));
                Some(shared)
            }
            None => {
                *guard = None;
                None
            }
        }
    }

    fn try_new() -> Option<Self> {
        let (sender, receiver) = mpsc::channel::<VariantTask>();
        let shared_rx = Arc::new(Mutex::new(receiver));
        let mut spawned = 0usize;

        for worker_idx in 0..HELPER_WORKERS {
            let rx = Arc::clone(&shared_rx);
            let result = thread::Builder::new()
                .name(format!("bridge-webp-{worker_idx}"))
                .spawn(move || {
                    worker_loop(&rx);
                });

            if result.is_ok() {
                spawned += 1;
            }
        }

        if spawned == 0 {
            return None;
        }

        Some(Self {
            sender,
            #[cfg(test)]
            worker_count: spawned,
        })
    }

    fn submit(
        &self,
        source: Arc<DecodedPixels>,
        target_width: u32,
        quality: u8,
        effort: u8,
        limits: ImageLimits,
    ) -> Result<mpsc::Receiver<Result<WebpVariant, ImageVariantError>>, ImageVariantError> {
        let (reply_tx, reply_rx) = mpsc::sync_channel(1);
        self.sender
            .send(VariantTask {
                source,
                target_width,
                quality,
                effort,
                limits,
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

fn worker_loop(rx: &Arc<Mutex<mpsc::Receiver<VariantTask>>>) {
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

        let target_width = task.target_width;
        let outcome = run_task_isolated(target_width, || {
            render_variant(
                &task.source,
                target_width,
                task.quality,
                task.effort,
                task.limits,
            )
            .map(|(variant, _)| variant)
        });

        let _ = task.reply.send(outcome);
    }
}

fn run_task_isolated<F>(target_width: u32, work: F) -> Result<WebpVariant, ImageVariantError>
where
    F: FnOnce() -> Result<WebpVariant, ImageVariantError>,
{
    match catch_unwind(AssertUnwindSafe(work)) {
        Ok(result) => result,
        Err(_) => Err(ImageVariantError::Encode {
            width: target_width,
            height: 0,
            reason: "variant worker panicked during resize/encode".to_owned(),
        }),
    }
}

/// Validates every requested width against source dimensions and limits, then renders all variants
/// using the fork-safe helper pool + calling thread (or inline if thread spawn is unavailable),
/// preserving input order.
pub(crate) fn render_all_parallel(
    source: Arc<DecodedPixels>,
    widths: &[u32],
    quality: u8,
    effort: u8,
    limits: ImageLimits,
) -> Result<Vec<WebpVariant>, ImageVariantError> {
    if widths.is_empty() {
        return Ok(Vec::new());
    }

    // Validate every target width, scaled height, and target pixel count BEFORE submitting any worker tasks.
    let (source_width, source_height) = source.dimensions();
    for &target_width in widths {
        validate_target_variant(source_width, source_height, target_width, limits)?;
    }

    if widths.len() == 1 {
        return Ok(vec![
            render_variant(&source, widths[0], quality, effort, limits)?.0,
        ]);
    }

    let Some(pool) = VariantPool::for_current_process() else {
        // Thread spawn unavailable (e.g. RLIMIT_NPROC): fall back cleanly to inline execution.
        return render_all_inline(&source, widths, quality, effort, limits);
    };

    let largest_idx = widths
        .iter()
        .enumerate()
        .max_by_key(|(_, w)| *w)
        .map_or(0, |(idx, _)| idx);

    let mut ordered: Vec<Option<WebpVariant>> = vec![None; widths.len()];
    let mut pending = Vec::with_capacity(widths.len() - 1);

    for (idx, &target_width) in widths.iter().enumerate() {
        if idx == largest_idx {
            continue;
        }
        match pool.submit(Arc::clone(&source), target_width, quality, effort, limits) {
            Ok(rx) => pending.push((idx, target_width, rx)),
            Err(_) => {
                // Pool channel unavailable: render this variant inline instead of failing unnecessarily.
                ordered[idx] =
                    Some(render_variant(&source, target_width, quality, effort, limits)?.0);
            }
        }
    }

    // Run the largest target width directly on the calling thread while helpers process smaller ones.
    let largest = render_variant(&source, widths[largest_idx], quality, effort, limits)?.0;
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

fn render_all_inline(
    source: &DecodedPixels,
    widths: &[u32],
    quality: u8,
    effort: u8,
    limits: ImageLimits,
) -> Result<Vec<WebpVariant>, ImageVariantError> {
    let mut out = Vec::with_capacity(widths.len());
    for &target_width in widths {
        out.push(render_variant(source, target_width, quality, effort, limits)?.0);
    }
    Ok(out)
}

#[cfg(test)]
mod tests;
