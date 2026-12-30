//! Sidecar plugin adapter for the first-party `laravel-rust` HTTP client crate.

use std::io::{self, Write};

use bridge_laravel_http::{
    HttpBatchItem, HttpBatchOutput, HttpBridgeError, LaravelHttpBridge, json_text_len,
};
use serde::Deserialize;
use serde_json::Value;
use serde_json::value::RawValue;

use laravel_rust_bridge_sidecar::{
    DEFAULT_MAX_RESPONSE_BYTES, HeldModuleFuture, HeldRawModuleFuture, ModuleFuture,
    RawModuleFuture, ReplyHold, RpcError, SidecarModule, effective_max_response_bytes,
    next_write_buf_capacity,
};

#[derive(Debug, Deserialize)]
struct SendBatchPayload {
    requests: Vec<HttpBatchItem>,
    #[serde(default)]
    max_concurrency: Option<usize>,
}

pub struct LaravelHttpModule {
    bridge: LaravelHttpBridge,
    max_response_bytes: usize,
}

impl LaravelHttpModule {
    #[cfg_attr(not(test), allow(dead_code))]
    #[must_use]
    pub fn new(bridge: LaravelHttpBridge) -> Self {
        Self::with_max_response_bytes(bridge, DEFAULT_MAX_RESPONSE_BYTES)
    }

    #[must_use]
    pub fn with_max_response_bytes(bridge: LaravelHttpBridge, max_response_bytes: usize) -> Self {
        Self {
            bridge,
            max_response_bytes: effective_max_response_bytes(max_response_bytes),
        }
    }

    #[cfg_attr(not(test), allow(dead_code))]
    #[must_use]
    pub fn max_response_bytes(&self) -> usize {
        self.max_response_bytes
    }
}

/// Bounded `io::Write` adapter that caps serialized JSON output at `limit` bytes without geometric
/// 2x buffer doubling past `limit`, failing fast before oversized batch outputs consume RAM.
struct BoundedJsonWriter<'a> {
    buf: &'a mut Vec<u8>,
    limit: usize,
    exceeded: bool,
}

impl<'a> BoundedJsonWriter<'a> {
    fn new(buf: &'a mut Vec<u8>, limit: usize) -> Self {
        Self {
            buf,
            limit,
            exceeded: false,
        }
    }

    #[cold]
    #[inline(never)]
    fn fail_limit(&mut self) -> io::Error {
        self.exceeded = true;
        io::Error::new(
            io::ErrorKind::WriteZero,
            "serialized batch output exceeds max_response_bytes",
        )
    }

    #[cold]
    #[inline(never)]
    fn grow_bounded(&mut self, needed: usize) {
        let current_cap = self.buf.capacity().min(self.limit).max(1);
        let target_cap = next_write_buf_capacity(current_cap, needed, self.limit);
        self.buf
            .reserve_exact(target_cap.saturating_sub(self.buf.len()));
    }
}

impl Write for BoundedJsonWriter<'_> {
    #[inline]
    fn write(&mut self, chunk: &[u8]) -> io::Result<usize> {
        let rem = self.limit.saturating_sub(self.buf.len());
        if chunk.len() > rem {
            return Err(self.fail_limit());
        }
        let needed = self.buf.len() + chunk.len();
        if needed > self.buf.capacity() {
            self.grow_bounded(needed);
        }
        self.buf.extend_from_slice(chunk);
        Ok(chunk.len())
    }

    #[inline]
    fn write_all(&mut self, chunk: &[u8]) -> io::Result<()> {
        let rem = self.limit.saturating_sub(self.buf.len());
        if chunk.len() > rem {
            return Err(self.fail_limit());
        }
        let needed = self.buf.len() + chunk.len();
        if needed > self.buf.capacity() {
            self.grow_bounded(needed);
        }
        self.buf.extend_from_slice(chunk);
        Ok(())
    }

    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

/// Returns `(min_serialized_bytes, estimated_serialized_bytes)` using exact JSON-escaped string
/// lengths (reusing the cached `body_json_len` computed during HTTP body budgeting) and saturating
/// arithmetic so neither estimation nor overflow can cause panics or unnecessary `Vec` reallocations.
fn batch_output_json_bounds(output: &HttpBatchOutput) -> (usize, usize) {
    let mut min_bytes = 0usize;
    let mut est_bytes = 128usize;

    for r in &output.responses {
        let key_json = json_text_len(&r.key);
        let url_json = json_text_len(&r.url);
        let body_json = r.effective_body_json_len();
        let err_kind_json = r.error_kind.as_deref().map_or(4, json_text_len);
        let err_msg_json = r.error_message.as_deref().map_or(4, json_text_len);

        let header_json: usize = r
            .headers
            .iter()
            .map(|(k, v)| {
                json_text_len(k)
                    .saturating_add(json_text_len(v))
                    .saturating_add(1)
            })
            .fold(0usize, usize::saturating_add);

        let multi_header_json: usize = r
            .header_values
            .iter()
            .map(|(k, vals)| {
                let vals_json = vals
                    .iter()
                    .map(|v| json_text_len(v))
                    .fold(0usize, usize::saturating_add);
                json_text_len(k).saturating_add(vals_json).saturating_add(3)
            })
            .fold(0usize, usize::saturating_add);

        let item_content = key_json
            .saturating_add(url_json)
            .saturating_add(body_json)
            .saturating_add(err_kind_json)
            .saturating_add(err_msg_json)
            .saturating_add(header_json)
            .saturating_add(multi_header_json);

        min_bytes = min_bytes.saturating_add(item_content);
        est_bytes = est_bytes.saturating_add(item_content).saturating_add(192);
    }

    (min_bytes, est_bytes)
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

        let (min_bytes, _) = batch_output_json_bounds(&output);
        if min_bytes > self.max_response_bytes {
            drop(hold);
            return (
                Err(RpcError {
                    code: "RESPONSE_TOO_LARGE".to_owned(),
                    message: format!(
                        "serialized batch output exceeds configured maximum of {} bytes",
                        self.max_response_bytes
                    ),
                }),
                None,
            );
        }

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

        // Pre-size using JSON-escaped lengths bounded by `self.max_response_bytes` and fail fast
        // before allocating or serializing frames that exceed the configured wire limit.
        let (min_bytes, estimated_bytes) = batch_output_json_bounds(&output);
        if min_bytes > self.max_response_bytes {
            drop(hold);
            return (
                Err(RpcError {
                    code: "RESPONSE_TOO_LARGE".to_owned(),
                    message: format!(
                        "serialized batch output exceeds configured maximum of {} bytes",
                        self.max_response_bytes
                    ),
                }),
                None,
            );
        }

        let mut json_buf = Vec::with_capacity(estimated_bytes.min(self.max_response_bytes));
        let mut writer = BoundedJsonWriter::new(&mut json_buf, self.max_response_bytes);
        match serde_json::to_writer(&mut writer, &output) {
            Ok(()) => {
                // SAFETY: `serde_json::to_writer` on `HttpBatchOutput` only emits valid UTF-8
                // bytes representing a single well-formed compact JSON object with no leading or
                // trailing whitespace (matching `serde_json::to_string` and `to_raw_value`).
                let json_str = unsafe { String::from_utf8_unchecked(json_buf) };
                // SAFETY: `json_str` was just emitted by `serde_json::to_writer` as a single
                // well-formed compact JSON value without surrounding whitespace, eliminating both
                // the redundant full-payload UTF-8 scan and the second JSON lexing pass.
                let raw = unsafe { RawValue::from_string_unchecked(json_str) };
                (Ok(raw), Some(ReplyHold::new(hold)))
            }
            Err(_) if writer.exceeded => {
                drop(hold);
                (
                    Err(RpcError {
                        code: "RESPONSE_TOO_LARGE".to_owned(),
                        message: format!(
                            "serialized batch output exceeds configured maximum of {} bytes",
                            self.max_response_bytes
                        ),
                    }),
                    None,
                )
            }
            Err(error) => {
                drop(hold);
                (
                    Err(RpcError {
                        code: "SERIALIZATION_ERROR".to_owned(),
                        message: format!("failed to serialize batch output: {error}"),
                    }),
                    None,
                )
            }
        }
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
