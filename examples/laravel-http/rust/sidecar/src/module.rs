//! Sidecar plugin adapter for the first-party `laravel-rust` HTTP client crate.

use std::io::{self, Write};

use bridge_laravel_http::{
    HttpBatchItem, HttpBatchOutput, HttpBridgeError, LaravelHttpBridge, json_text_len,
};
use serde::de::{self, DeserializeSeed, MapAccess, SeqAccess, Visitor};
use serde_json::Value;
use serde_json::value::RawValue;

use laravel_rust_bridge_sidecar::{
    DEFAULT_MAX_RESPONSE_BYTES, HeldModuleFuture, HeldRawModuleFuture, ModuleFuture,
    RawModuleFuture, ReplyHold, RpcError, SidecarModule, effective_max_response_bytes,
    next_write_buf_capacity,
};

const BATCH_LIMIT_MARKER: &str = "__RR_BATCH_LIMIT_EXCEEDED__:";

#[derive(Debug)]
struct SendBatchPayload {
    requests: Vec<HttpBatchItem>,
    max_concurrency: Option<usize>,
}

struct BoundedRequestsSeed {
    max_batch_size: usize,
}

impl<'de> DeserializeSeed<'de> for BoundedRequestsSeed {
    type Value = Vec<HttpBatchItem>;

    fn deserialize<D>(self, deserializer: D) -> Result<Self::Value, D::Error>
    where
        D: serde::Deserializer<'de>,
    {
        struct RequestsVisitor {
            max_batch_size: usize,
        }

        impl<'de> Visitor<'de> for RequestsVisitor {
            type Value = Vec<HttpBatchItem>;

            fn expecting(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
                formatter.write_str("a sequence of HTTP batch request items")
            }

            fn visit_seq<A>(self, mut seq: A) -> Result<Self::Value, A::Error>
            where
                A: SeqAccess<'de>,
            {
                let hint = seq
                    .size_hint()
                    .unwrap_or(0)
                    .min(self.max_batch_size)
                    .min(1024);
                let mut items = Vec::with_capacity(hint);
                while let Some(item) = seq.next_element::<HttpBatchItem>()? {
                    if items.len() >= self.max_batch_size {
                        return Err(de::Error::custom(format!(
                            "{BATCH_LIMIT_MARKER}batch size exceeds maximum of {} requests",
                            self.max_batch_size
                        )));
                    }
                    items.push(item);
                }
                Ok(items)
            }
        }

        deserializer.deserialize_seq(RequestsVisitor {
            max_batch_size: self.max_batch_size,
        })
    }
}

struct SendBatchPayloadSeed {
    max_batch_size: usize,
}

impl<'de> DeserializeSeed<'de> for SendBatchPayloadSeed {
    type Value = SendBatchPayload;

    fn deserialize<D>(self, deserializer: D) -> Result<Self::Value, D::Error>
    where
        D: serde::Deserializer<'de>,
    {
        struct PayloadVisitor {
            max_batch_size: usize,
        }

        impl<'de> Visitor<'de> for PayloadVisitor {
            type Value = SendBatchPayload;

            fn expecting(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
                formatter.write_str("a send_batch payload object")
            }

            fn visit_map<A>(self, mut map: A) -> Result<Self::Value, A::Error>
            where
                A: MapAccess<'de>,
            {
                let mut requests: Option<Vec<HttpBatchItem>> = None;
                let mut max_concurrency: Option<usize> = None;
                while let Some(key) = map.next_key::<String>()? {
                    match key.as_str() {
                        "requests" => {
                            if requests.is_some() {
                                return Err(de::Error::duplicate_field("requests"));
                            }
                            requests = Some(map.next_value_seed(BoundedRequestsSeed {
                                max_batch_size: self.max_batch_size,
                            })?);
                        }
                        "max_concurrency" => {
                            if max_concurrency.is_some() {
                                return Err(de::Error::duplicate_field("max_concurrency"));
                            }
                            max_concurrency = map.next_value()?;
                        }
                        _ => {
                            let _: de::IgnoredAny = map.next_value()?;
                        }
                    }
                }
                let requests = requests.ok_or_else(|| de::Error::missing_field("requests"))?;
                Ok(SendBatchPayload {
                    requests,
                    max_concurrency,
                })
            }
        }

        deserializer.deserialize_map(PayloadVisitor {
            max_batch_size: self.max_batch_size,
        })
    }
}

fn parse_batch_error(error: serde_json::Error) -> RpcError {
    let raw = error.to_string();
    if let Some((_, detail)) = raw.split_once(BATCH_LIMIT_MARKER) {
        return RpcError {
            code: "INVALID_INPUT".to_owned(),
            message: detail.to_owned(),
        };
    }
    RpcError {
        code: "INVALID_PAYLOAD".to_owned(),
        message: format!("failed to parse send_batch payload: {raw}"),
    }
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

        let seed = SendBatchPayloadSeed {
            max_batch_size: self.bridge.policy().max_batch_size,
        };
        let parsed = match seed.deserialize(payload) {
            Ok(parsed) => parsed,
            Err(error) => return (Err(parse_batch_error(error)), None),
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

        let seed = SendBatchPayloadSeed {
            max_batch_size: self.bridge.policy().max_batch_size,
        };
        let mut de = serde_json::Deserializer::from_str(payload.get());
        let parsed = match seed
            .deserialize(&mut de)
            .and_then(|val| de.end().map(|()| val))
        {
            Ok(parsed) => parsed,
            Err(error) => return (Err(parse_batch_error(error)), None),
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
