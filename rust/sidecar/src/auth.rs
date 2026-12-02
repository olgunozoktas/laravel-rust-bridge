//! Constant-time shared-secret authentication helper for the sidecar RPC layer.

/// Compares two byte slices in constant time with respect to their contents.
#[must_use]
pub fn constant_time_eq(left: &[u8], right: &[u8]) -> bool {
    if left.len() != right.len() {
        return false;
    }

    let mut diff: u8 = 0;
    for (&a, &b) in left.iter().zip(right.iter()) {
        diff |= a ^ b;
    }
    diff == 0
}

/// Optional shared-secret verifier configured from an environment variable.
#[derive(Clone, Debug, Default)]
pub struct AuthGuard {
    expected: Option<String>,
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
