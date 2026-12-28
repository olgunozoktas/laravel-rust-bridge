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

/// Exact lossy UTF-8 byte length and JSON-encoded string length computed in one UTF-8 pass.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) struct Utf8LossyMetrics {
    pub(crate) lossy_len: usize,
    pub(crate) json_text_len: usize,
}

/// Computes both the exact byte length and JSON-encoded string length (with surrounding quotes)
/// of `String::from_utf8_lossy(bytes)` in a single pass without allocating a `String`.
///
/// Each maximal invalid UTF-8 subsequence (1–3 bytes) expands to U+FFFD (3 UTF-8 bytes, no JSON
/// escaping), so binary payloads cannot trigger an unchecked 3x heap allocation spike before limits
/// are verified.
pub(crate) fn utf8_lossy_metrics(bytes: &[u8]) -> Utf8LossyMetrics {
    let mut lossy_len = 0usize;
    let mut json_len = 2usize;
    for chunk in bytes.utf8_chunks() {
        let valid = chunk.valid();
        lossy_len = lossy_len.saturating_add(valid.len());
        for byte in valid.bytes() {
            json_len = json_len.saturating_add(match byte {
                b'"' | b'\\' | b'\n' | b'\r' | b'\t' | 0x08 | 0x0c => 2,
                0x00..=0x1f => 6,
                _ => 1,
            });
        }
        if !chunk.invalid().is_empty() {
            let rep_len = char::REPLACEMENT_CHARACTER.len_utf8();
            lossy_len = lossy_len.saturating_add(rep_len);
            // U+FFFD is 3 UTF-8 bytes and requires no JSON escaping.
            json_len = json_len.saturating_add(rep_len);
        }
    }
    Utf8LossyMetrics {
        lossy_len,
        json_text_len: json_len,
    }
}

/// Computes the raw byte length of all response header names and values before cloning/extraction.
pub(crate) fn headers_raw_bytes(headers: &laravel::http::HeaderMap) -> usize {
    headers
        .iter()
        .map(|(name, value)| name.as_str().len().saturating_add(value.as_bytes().len()))
        .fold(0usize, usize::saturating_add)
}

/// Computes the budgeted byte footprint of ASCII-convertible response headers across both the in-memory
/// `BTreeMap` / JSON value copy and the serialized JSON frame text.
pub(crate) fn headers_budget_bytes(headers: &laravel::http::HeaderMap) -> usize {
    headers
        .iter()
        .filter_map(|(name, value)| {
            value.to_str().ok().map(|text| {
                name.as_str()
                    .len()
                    .saturating_add(text.len())
                    .saturating_add(json_text_len(name.as_str()))
                    .saturating_add(json_text_len(text))
            })
        })
        .fold(0usize, usize::saturating_add)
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
