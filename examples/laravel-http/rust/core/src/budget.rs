//! A process-wide budget for response body bytes.
//!
//! Each `send_batch` call reads response bodies into memory. The per-response limit bounds one body, and the batch
//! size bounds one call, but many calls on many connections can still hold a large total. One [`ByteBudget`] is
//! shared by every clone of a [`crate::LaravelHttpBridge`]: a body takes bytes from it while it is read, and gives
//! them back when its batch returns (or at once, when the item fails).
//!
//! A kept body also reserves its reply copies (the JSON value and the JSON text of the reply frame) before they
//! exist, so the budget bounds every copy, not only the bytes read.

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

/// The length of `text` as a JSON string, with its two quotes, as `serde_json` writes it: `"` and `\` and the
/// control bytes `\n`, `\r`, `\t`, `\b`, `\f` take 2 bytes; the other control bytes take 6 (`\u00XX`).
pub(crate) fn json_text_len(text: &str) -> usize {
    2 + text
        .bytes()
        .map(|byte| match byte {
            b'"' | b'\\' | b'\n' | b'\r' | b'\t' | 0x08 | 0x0c => 2,
            0x00..=0x1f => 6,
            _ => 1,
        })
        .sum::<usize>()
}

/// A shared byte count with a fixed limit.
#[derive(Debug)]
pub(crate) struct ByteBudget {
    limit: usize,
    used: AtomicUsize,
}

impl ByteBudget {
    pub(crate) fn new(limit: usize) -> Arc<Self> {
        Arc::new(Self {
            limit,
            used: AtomicUsize::new(0),
        })
    }

    /// Bytes that responses hold now.
    pub(crate) fn used(&self) -> usize {
        self.used.load(Ordering::Acquire)
    }

    /// An empty reservation that gives its bytes back when it is dropped.
    pub(crate) fn reservation(self: &Arc<Self>) -> Reservation {
        Reservation {
            budget: Arc::clone(self),
            bytes: 0,
        }
    }

    fn try_take(&self, bytes: usize) -> bool {
        self.used
            .try_update(Ordering::AcqRel, Ordering::Acquire, |used| {
                used.checked_add(bytes).filter(|total| *total <= self.limit)
            })
            .is_ok()
    }

    fn give_back(&self, bytes: usize) {
        self.used.fetch_sub(bytes, Ordering::AcqRel);
    }
}

/// The kept bodies of one batch in the shared response budget. Dropping it gives their bytes back.
///
/// [`crate::LaravelHttpBridge::send_batch_held`] returns it with the output: keep it until the output's bodies are
/// gone (for a sidecar: until the reply is written).
#[derive(Debug)]
#[must_use = "dropping the hold gives the bytes back at once"]
pub struct ResponseHold(#[allow(dead_code)] pub(crate) Vec<Reservation>);

/// The bytes that one response holds in a [`ByteBudget`]. Dropping it gives them back.
#[derive(Debug)]
pub(crate) struct Reservation {
    budget: Arc<ByteBudget>,
    bytes: usize,
}

impl Reservation {
    /// Takes `bytes` more from the budget. Returns `false`, and takes nothing, when the budget has not enough left.
    pub(crate) fn grow(&mut self, bytes: usize) -> bool {
        if !self.budget.try_take(bytes) {
            return false;
        }
        self.bytes += bytes;
        true
    }
}

impl Drop for Reservation {
    fn drop(&mut self) {
        if self.bytes > 0 {
            self.budget.give_back(self.bytes);
        }
    }
}

#[cfg(test)]
mod tests;
