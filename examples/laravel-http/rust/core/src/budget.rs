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

#[inline]
const fn has_byte(word: u64, byte: u8) -> bool {
    const LO: u64 = 0x0101_0101_0101_0101;
    const HI: u64 = 0x8080_8080_8080_8080;
    let x = word ^ (LO * (byte as u64));
    (x.wrapping_sub(LO) & !x & HI) != 0
}

#[inline]
const fn word_needs_json_escape_scan(word: u64) -> bool {
    const LO: u64 = 0x0101_0101_0101_0101;
    const HI: u64 = 0x8080_8080_8080_8080;
    const CTRL_MASK: u64 = 0x20 * LO;
    // Fast-path skips any 8-byte word whose bytes are all >= 0x20 (including non-ASCII UTF-8
    // bytes 0x80..=0xFF) and neither `"` (0x22) nor `\` (0x5C). Only control bytes (< 0x20),
    // `"`, or `\` trigger exact per-byte escape counting for that 8-byte word.
    (word.wrapping_sub(CTRL_MASK) & !word & HI) != 0
        || has_byte(word, b'"')
        || has_byte(word, b'\\')
}

#[inline]
const fn json_escape_extra(byte: u8) -> usize {
    match byte {
        b'"' | b'\\' | b'\n' | b'\r' | b'\t' | 0x08 | 0x0c => 1,
        0x00..=0x1f => 5,
        _ => 0,
    }
}

/// Counts extra JSON escape bytes beyond `bytes.len()` using SWAR 8-byte word scanning.
fn json_escape_extra_bytes(bytes: &[u8]) -> usize {
    let mut extra = 0usize;
    let (chunks, remainder) = bytes.as_chunks::<8>();

    for chunk in chunks {
        let word = u64::from_ne_bytes(*chunk);
        if word_needs_json_escape_scan(word) {
            for &byte in chunk {
                extra = extra.saturating_add(json_escape_extra(byte));
            }
        }
    }

    for &byte in remainder {
        extra = extra.saturating_add(json_escape_extra(byte));
    }

    extra
}

/// The length of `text` as a JSON string, with its two quotes, as `serde_json` writes it: `"` and `\` and the
/// control bytes `\n`, `\r`, `\t`, `\b`, `\f` take 2 bytes; the other control bytes take 6 (`\u00XX`).
#[must_use]
pub fn json_text_len(text: &str) -> usize {
    let bytes = text.as_bytes();
    2usize
        .saturating_add(bytes.len())
        .saturating_add(json_escape_extra_bytes(bytes))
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
        json_len = json_len
            .saturating_add(valid.len())
            .saturating_add(json_escape_extra_bytes(valid.as_bytes()));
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
/// `BTreeMap` / JSON value copy and the serialized JSON frame text (including `header_values` lists
/// whenever a response header appears more than once).
pub(crate) fn headers_budget_bytes(headers: &laravel::http::HeaderMap) -> usize {
    let mut total = 0usize;
    for name in headers.keys() {
        let key = name.as_str();
        let mut count = 0usize;
        let mut sum_val_len = 0usize;
        let mut sum_json_val_len = 0usize;
        for value in headers.get_all(name) {
            if let Ok(text) = value.to_str() {
                count += 1;
                sum_val_len = sum_val_len.saturating_add(text.len());
                sum_json_val_len = sum_json_val_len.saturating_add(json_text_len(text));
            }
        }
        if count == 0 {
            continue;
        }
        let key_json_len = json_text_len(key);
        if count == 1 {
            total = total
                .saturating_add(key.len())
                .saturating_add(sum_val_len)
                .saturating_add(key_json_len)
                .saturating_add(sum_json_val_len);
        } else {
            // Combined `headers[key]` entry + lossless `header_values[key]` Vec<String> & JSON array.
            let sep_overhead = (count - 1).saturating_mul(2);
            let combined_copy = key
                .len()
                .saturating_add(sum_val_len)
                .saturating_add(sep_overhead)
                .saturating_add(key_json_len)
                .saturating_add(sum_json_val_len)
                .saturating_add(sep_overhead);
            let list_copy = key
                .len()
                .saturating_add(sum_val_len)
                .saturating_add(key_json_len)
                .saturating_add(sum_json_val_len)
                .saturating_add(count.saturating_add(2));
            total = total
                .saturating_add(combined_copy)
                .saturating_add(list_copy);
        }
    }
    total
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
