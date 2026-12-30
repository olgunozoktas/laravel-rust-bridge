//! Sidecar plugin adapter for the first-party `laravel-rust` HTTP client crate.

use bridge_laravel_http::{HttpBatchItem, HttpBridgeError, LaravelHttpBridge};
use serde::Deserialize;
use serde_json::Value;
use serde_json::value::RawValue;

use laravel_rust_bridge_sidecar::{
    HeldModuleFuture, HeldRawModuleFuture, ModuleFuture, RawModuleFuture, ReplyHold, RpcError,
    SidecarModule,
};

#[derive(Debug, Deserialize)]
struct SendBatchPayload {
    requests: Vec<HttpBatchItem>,
    #[serde(default)]
    max_concurrency: Option<usize>,
}

pub struct LaravelHttpModule {
    bridge: LaravelHttpBridge,
}

impl LaravelHttpModule {
    #[must_use]
    pub fn new(bridge: LaravelHttpBridge) -> Self {
        Self { bridge }
    }
}

impl SidecarModule for LaravelHttpModule {
    fn name(&self) -> &'static str {
        "laravel-http"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["send_batch"]
    }

    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move { self.run(action, payload).await.0 })
    }

    /// The server keeps the batch's response budget until it has written the reply, so the budget also counts the
    /// reply's copies of the bodies.
    fn handle_held<'a>(&'a self, action: &'a str, payload: Value) -> HeldModuleFuture<'a> {
        Box::pin(self.run(action, payload))
    }

    /// Zero-DOM fast path: parses the raw JSON payload directly into `SendBatchPayload` and serializes
    /// `HttpBatchOutput` straight into `Box<RawValue>`, eliminating double `serde_json::Value` DOM trees.
    fn handle_raw<'a>(&'a self, action: &'a str, payload: &'a RawValue) -> RawModuleFuture<'a> {
        Box::pin(async move { self.run_raw(action, payload).await.0 })
    }

    /// Server hot-path raw-JSON handler keeping the batch's `ReplyHold` alive until the response is flushed.
    fn handle_raw_held<'a>(
        &'a self,
        action: &'a str,
        payload: &'a RawValue,
    ) -> Option<HeldRawModuleFuture<'a>> {
        Some(Box::pin(self.run_raw(action, payload)))
    }
}

impl LaravelHttpModule {
    async fn run(
        &self,
        action: &str,
        payload: Value,
    ) -> (Result<Value, RpcError>, Option<ReplyHold>) {
        if action != "send_batch" {
            return (
                Err(RpcError {
                    code: "UNKNOWN_ACTION".to_owned(),
                    message: format!("unsupported action `laravel-http.{action}`"),
                }),
                None,
            );
        }

        let parsed: SendBatchPayload = match serde_json::from_value(payload) {
            Ok(parsed) => parsed,
            Err(error) => {
                return (
                    Err(RpcError {
                        code: "INVALID_PAYLOAD".to_owned(),
                        message: format!("failed to parse send_batch payload: {error}"),
                    }),
                    None,
                );
            }
        };

        let (output, hold) = match self
            .bridge
            .send_batch_held(parsed.requests, parsed.max_concurrency)
            .await
        {
            Ok(sent) => sent,
            Err(error) => {
                return (
                    Err(RpcError {
                        code: http_error_code(&error).to_owned(),
                        message: error.to_string(),
                    }),
                    None,
                );
            }
        };

        let value = serde_json::to_value(output).map_err(|error| RpcError {
            code: "SERIALIZATION_ERROR".to_owned(),
            message: format!("failed to serialize batch output: {error}"),
        });
        (value, Some(ReplyHold::new(hold)))
    }

    async fn run_raw(
        &self,
        action: &str,
        payload: &RawValue,
    ) -> (Result<Box<RawValue>, RpcError>, Option<ReplyHold>) {
        if action != "send_batch" {
            return (
                Err(RpcError {
                    code: "UNKNOWN_ACTION".to_owned(),
                    message: format!("unsupported action `laravel-http.{action}`"),
                }),
                None,
            );
        }

        let parsed: SendBatchPayload = match serde_json::from_str(payload.get()) {
            Ok(parsed) => parsed,
            Err(error) => {
                return (
                    Err(RpcError {
                        code: "INVALID_PAYLOAD".to_owned(),
                        message: format!("failed to parse send_batch payload: {error}"),
                    }),
                    None,
                );
            }
        };

        let (output, hold) = match self
            .bridge
            .send_batch_held(parsed.requests, parsed.max_concurrency)
            .await
        {
            Ok(sent) => sent,
            Err(error) => {
                return (
                    Err(RpcError {
                        code: http_error_code(&error).to_owned(),
                        message: error.to_string(),
                    }),
                    None,
                );
            }
        };

        // Pre-size the JSON buffer from total body and metadata lengths to avoid ~15 geometric-growth
        // Vec reallocations/copies on multi-megabyte HTTP batch responses.
        let estimated_bytes: usize = output
            .responses
            .iter()
            .map(|r| {
                let header_bytes: usize = r
                    .headers
                    .iter()
                    .map(|(k, v)| k.len().saturating_add(v.len()).saturating_add(8))
                    .sum();
                let multi_header_bytes: usize = r
                    .header_values
                    .iter()
                    .map(|(k, vals)| {
                        let vals_len: usize = vals.iter().map(|v| v.len().saturating_add(4)).sum();
                        k.len().saturating_add(vals_len).saturating_add(8)
                    })
                    .sum();
                r.body
                    .as_deref()
                    .map_or(0, str::len)
                    .saturating_add(r.url.len())
                    .saturating_add(header_bytes)
                    .saturating_add(multi_header_bytes)
                    .saturating_add(192)
            })
            .sum::<usize>()
            .saturating_add(128);

        let mut json_buf = Vec::with_capacity(estimated_bytes);
        let raw = serde_json::to_writer(&mut json_buf, &output)
            .map_err(|error| RpcError {
                code: "SERIALIZATION_ERROR".to_owned(),
                message: format!("failed to serialize batch output: {error}"),
            })
            .map(|()| {
                // SAFETY: `serde_json::to_writer` on `HttpBatchOutput` only emits valid UTF-8
                // bytes representing a single well-formed compact JSON object with no leading or
                // trailing whitespace (matching `serde_json::to_string` and `to_raw_value`).
                let json_str = unsafe { String::from_utf8_unchecked(json_buf) };
                // SAFETY: `json_str` was just emitted by `serde_json::to_writer` as a single
                // well-formed compact JSON value without surrounding whitespace, eliminating both
                // the redundant full-payload UTF-8 scan and the second JSON lexing pass.
                unsafe { RawValue::from_string_unchecked(json_str) }
            });
        (raw, Some(ReplyHold::new(hold)))
    }
}

fn http_error_code(error: &HttpBridgeError) -> &'static str {
    match error {
        HttpBridgeError::EmptyBatch
        | HttpBridgeError::BatchTooLarge { .. }
        | HttpBridgeError::EmptyKey
        | HttpBridgeError::DuplicateKey(_)
        | HttpBridgeError::InvalidMethod { .. }
        | HttpBridgeError::EmptyUrl { .. }
        | HttpBridgeError::InvalidHeaders { .. }
        | HttpBridgeError::InvalidConcurrency(_) => "INVALID_INPUT",
    }
}

#[cfg(test)]
mod hold_tests;
#[cfg(test)]
mod tests;
