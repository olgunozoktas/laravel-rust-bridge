//! Constant-time shared-secret authentication helper for the sidecar RPC layer.

use std::fmt;
use std::hint::black_box;

/// Compares two byte slices in constant time with respect to `left.len()` (the expected secret),
/// avoiding early-exit branches and preventing shorter/empty `right` inputs from leaking `left.len()`.
#[must_use]
pub fn constant_time_eq(left: &[u8], right: &[u8]) -> bool {
    let mut diff: usize = left.len() ^ right.len();
    for (i, &a) in left.iter().enumerate() {
        let b = right.get(i).copied().unwrap_or(0);
        diff |= usize::from(a ^ b);
    }
    black_box(diff) == 0
}

/// Optional shared-secret verifier configured from an environment variable.
///
/// Implements a custom [`fmt::Debug`] so the raw secret can never appear in logs or panic output.
#[derive(Clone, Default)]
pub struct AuthGuard {
    expected: Option<String>,
}

impl fmt::Debug for AuthGuard {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("AuthGuard")
            .field("enabled", &self.expected.is_some())
            .field("expected", &self.expected.as_ref().map(|_| "[REDACTED]"))
            .finish()
    }
}

impl AuthGuard {
    #[must_use]
    pub fn disabled() -> Self {
        Self { expected: None }
    }

    #[must_use]
    pub fn with_token(token: String) -> Self {
        Self {
            expected: Some(token),
        }
    }

    #[must_use]
    pub fn is_enabled(&self) -> bool {
        self.expected.is_some()
    }

    #[must_use]
    pub fn verify(&self, provided: Option<&str>) -> bool {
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
}
