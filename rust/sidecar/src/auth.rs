//! Constant-time shared-secret authentication helper for the sidecar RPC layer.

use std::fmt;
use std::hint::black_box;

/// Compares two byte slices in constant time with respect to `left.len()` (the expected secret),
/// using branchless conditional indexing and masking so shorter/empty `right` inputs neither
/// branch inside the loop nor leak `left.len()`.
#[must_use]
pub fn constant_time_eq(left: &[u8], right: &[u8]) -> bool {
    let mut diff: usize = left.len() ^ right.len();
    let right_len = right.len();
    let fallback = [0u8; 1];
    let (buf, max_idx, active_mask): (&[u8], usize, u8) = if right_len == 0 {
        (&fallback, 0, 0)
    } else {
        (right, right_len - 1, 0xff)
    };

    for (i, &a) in left.iter().enumerate() {
        let in_bounds = usize::from(i < right_len);
        let idx = if i < right_len { i } else { max_idx };
        let mask = 0u8.wrapping_sub(in_bounds as u8) & active_mask;
        let b = black_box(buf[idx]) & mask;
        diff |= usize::from(black_box(a) ^ b);
    }

    black_box(diff) == 0
}

/// Volatile-zeroizes a mutable byte slice in place using word-sized volatile stores for the
/// aligned interior and byte-sized volatile stores for unaligned prefix/suffix bytes, so secrets
/// do not linger in heap memory while maximizing memory bandwidth on multi-MiB frames.
pub(crate) fn zeroize_slice(buf: &mut [u8]) {
    // SAFETY: `usize` has no invalid bit patterns and `align_to_mut` guarantees proper alignment
    // and non-overlapping disjoint sub-slices covering every byte of `buf`.
    let (prefix, words, suffix) = unsafe { buf.align_to_mut::<usize>() };
    for byte in prefix {
        unsafe { std::ptr::write_volatile(byte, 0) };
    }
    for word in words {
        unsafe { std::ptr::write_volatile(word, 0) };
    }
    for byte in suffix {
        unsafe { std::ptr::write_volatile(byte, 0) };
    }
    std::sync::atomic::compiler_fence(std::sync::atomic::Ordering::SeqCst);
}

/// Volatile-zeroizes a uniquely owned `Vec<u8>` buffer in place so secrets do not linger in freed heap memory.
pub(crate) fn zeroize_bytes(buf: &mut Vec<u8>) {
    zeroize_slice(buf.as_mut_slice());
    buf.clear();
}

/// Volatile-zeroizes a uniquely owned `String` buffer in place so secrets do not linger in freed heap memory.
pub(crate) fn zeroize_string(secret: &mut String) {
    // SAFETY: `secret` is uniquely owned and immediately cleared after volatile zeroing.
    let bytes = unsafe { secret.as_bytes_mut() };
    zeroize_slice(bytes);
    secret.clear();
}

/// Trims leading/trailing whitespace from an auth token (matching PHP's `trim()`), volatile-zeroizing
/// the original allocation whenever a trimmed copy is created or the token is blank.
pub(crate) fn normalize_auth_token(mut token: String) -> Option<String> {
    let trimmed = token.trim();
    if trimmed.is_empty() {
        zeroize_string(&mut token);
        return None;
    }
    if trimmed.len() == token.len() {
        return Some(token);
    }
    let normalized = trimmed.to_owned();
    zeroize_string(&mut token);
    Some(normalized)
}

/// Optional shared-secret verifier configured from an environment variable.
///
/// Implements a custom [`fmt::Debug`] so the raw secret can never appear in logs or panic output,
/// and volatile-zeroizes the backing secret bytes on [`Drop`].
#[derive(Clone, Default)]
pub struct AuthGuard {
    expected: Option<String>,
    /// Set when an empty or whitespace-only token was passed to [`AuthGuard::with_token`],
    /// keeping authentication fail-closed so no request can authenticate against a blank secret.
    reject_all: bool,
}

impl Drop for AuthGuard {
    fn drop(&mut self) {
        if let Some(mut secret) = self.expected.take() {
            zeroize_string(&mut secret);
        }
    }
}

impl fmt::Debug for AuthGuard {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("AuthGuard")
            .field("enabled", &self.is_enabled())
            .field(
                "expected",
                &if self.expected.is_some() || self.reject_all {
                    Some("[REDACTED]")
                } else {
                    None
                },
            )
            .finish()
    }
}

impl AuthGuard {
    #[must_use]
    pub fn disabled() -> Self {
        Self {
            expected: None,
            reject_all: false,
        }
    }

    /// Creates an enabled [`AuthGuard`] for `token`, trimming leading/trailing whitespace to match
    /// PHP's `trim()` and rejecting empty or whitespace-only tokens.
    ///
    /// # Errors
    ///
    /// Returns an error if `token` is empty or contains only whitespace (zeroizing the input first).
    pub fn try_with_token(token: String) -> Result<Self, &'static str> {
        let Some(normalized) = normalize_auth_token(token) else {
            return Err("sidecar auth token cannot be empty or whitespace-only");
        };
        Ok(Self {
            expected: Some(normalized),
            reject_all: false,
        })
    }

    /// Creates an enabled [`AuthGuard`], trimming leading/trailing whitespace to match PHP's `trim()`.
    /// If `token` is empty or whitespace-only, the input is zeroized and the resulting guard fails
    /// closed (rejecting every request).
    #[must_use]
    pub fn with_token(token: String) -> Self {
        let Some(normalized) = normalize_auth_token(token) else {
            return Self {
                expected: None,
                reject_all: true,
            };
        };
        Self {
            expected: Some(normalized),
            reject_all: false,
        }
    }

    #[must_use]
    pub fn is_enabled(&self) -> bool {
        self.expected.is_some() || self.reject_all
    }

    #[must_use]
    pub fn verify(&self, provided: Option<&str>) -> bool {
        if self.reject_all {
            return false;
        }
        match (&self.expected, provided) {
            (None, _) => true,
            (Some(expected), Some(actual)) => {
                constant_time_eq(expected.as_bytes(), actual.as_bytes())
            }
            (Some(_), None) => false,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn verifies_tokens_in_constant_time_and_redacts_debug() {
        assert!(constant_time_eq(b"secret-123", b"secret-123"));
        assert!(!constant_time_eq(b"secret-123", b"secret-124"));
        assert!(!constant_time_eq(b"secret", b"secret-longer"));
        assert!(!constant_time_eq(b"secret-longer", b"secret"));
        assert!(!constant_time_eq(b"secret", b""));
        assert!(!constant_time_eq(b"", b"secret"));
        assert!(constant_time_eq(b"", b""));
        assert!(!constant_time_eq(b"a\0", b"a"));

        let disabled = AuthGuard::disabled();
        assert!(!disabled.is_enabled());
        assert!(disabled.verify(None));

        let enabled = AuthGuard::with_token("top-secret-token".to_owned());
        assert!(enabled.is_enabled());
        assert!(!enabled.verify(None));
        assert!(!enabled.verify(Some("")));
        assert!(!enabled.verify(Some("wrong")));
        assert!(enabled.verify(Some("top-secret-token")));

        let rendered = format!("{enabled:?}");
        assert!(!rendered.contains("top-secret-token"));
        assert!(rendered.contains("[REDACTED]"));
    }

    #[test]
    fn v070_rejects_empty_and_whitespace_only_tokens() {
        for blank in ["", " ", "   \t\r\n  "] {
            assert!(AuthGuard::try_with_token(blank.to_owned()).is_err());

            let guard = AuthGuard::with_token(blank.to_owned());
            assert!(guard.is_enabled());
            assert!(!guard.verify(None));
            assert!(!guard.verify(Some("")));
            assert!(!guard.verify(Some(blank)));
            assert!(!guard.verify(Some("anything")));
        }

        let valid = AuthGuard::try_with_token("real-secret".to_owned()).expect("valid token");
        assert!(valid.is_enabled());
        assert!(valid.verify(Some("real-secret")));
    }

    #[test]
    fn v090_trims_leading_and_trailing_whitespace_on_auth_token() {
        let from_try =
            AuthGuard::try_with_token("  \tsecret-token\r\n ".to_owned()).expect("trimmed token");
        assert!(from_try.verify(Some("secret-token")));
        assert!(!from_try.verify(Some("  \tsecret-token\r\n ")));

        let from_with = AuthGuard::with_token("\n secret-token \t".to_owned());
        assert!(from_with.verify(Some("secret-token")));
        assert!(!from_with.verify(Some("\n secret-token \t")));
    }

    #[test]
    fn v0140_zeroize_slice_clears_aligned_and_unaligned_buffers() {
        for len in [0usize, 1, 2, 3, 7, 8, 9, 15, 16, 17, 31, 32, 63, 64, 4097] {
            let mut buf = vec![0xA5u8; len + 16];
            for offset in 0..=8usize.min(buf.len().saturating_sub(len)) {
                buf.fill(0xA5);
                zeroize_slice(&mut buf[offset..offset + len]);
                assert!(
                    buf[..offset].iter().all(|&b| b == 0xA5),
                    "prefix sentinel disturbed for len={len}, offset={offset}"
                );
                assert!(
                    buf[offset..offset + len].iter().all(|&b| b == 0),
                    "target slice not zeroized for len={len}, offset={offset}"
                );
                assert!(
                    buf[offset + len..].iter().all(|&b| b == 0xA5),
                    "suffix sentinel disturbed for len={len}, offset={offset}"
                );
            }
        }
    }
}
