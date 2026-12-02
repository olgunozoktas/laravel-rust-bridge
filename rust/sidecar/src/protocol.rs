//! Shared NDJSON RPC framing and module dispatch router for the sidecar daemon.
//!
//! Adding a new out-of-process Rust crate requires:
//! 1. Adding the crate field to [`ModuleRegistry`]
//! 2. Adding a match arm in [`ModuleRegistry::dispatch`]

use bridge_laravel_http::{HttpBatchItem, HttpBridgeError, LaravelHttpBridge};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

/// Protocol contract version verified by PHP's `SidecarTransport`.
pub const PROTOCOL_VERSION: u32 = 1;

/// Incoming NDJSON request frame from PHP.
#[derive(Debug, Deserialize)]
pub struct RpcRequest {
    pub id: String,
    pub module: String,
    pub action: String,
    #[serde(default)]
    pub payload: Value,
}

/// Outgoing NDJSON response frame returned to PHP.
#[derive(Debug, Serialize)]
pub struct RpcResponse {
    pub id: String,
    pub ok: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub result: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub error: Option<RpcError>,
}

/// Structured error returned inside an [`RpcResponse`].
#[derive(Debug, Serialize)]
pub struct RpcError {
    pub code: String,
    pub message: String,
}

impl RpcResponse {
    #[must_use]
    pub fn ok(id: String, result: Value) -> Self {
        Self {
            id,
            ok: true,
            result: Some(result),
            error: None,
        }
    }

    #[must_use]
    pub fn err(id: String, code: impl Into<String>, message: impl Into<String>) -> Self {
        Self {
            id,
            ok: false,
            result: None,
            error: Some(RpcError {
                code: code.into(),
                message: message.into(),
            }),
        }
    }
}

#[derive(Debug, Deserialize)]
struct SendBatchPayload {
    requests: Vec<HttpBatchItem>,
    #[serde(default)]
    max_concurrency: Option<usize>,
}

/// Registry of long-lived out-of-process Rust modules running on the shared Tokio runtime.
#[derive(Clone, Debug)]
pub struct ModuleRegistry {
    http: LaravelHttpBridge,
}

impl ModuleRegistry {
    #[must_use]
    pub fn new(http: LaravelHttpBridge) -> Self {
        Self { http }
    }

    /// Dispatches a decoded RPC request to the matching module action.
    pub async fn dispatch(&self, request: RpcRequest) -> RpcResponse {
        let id = request.id;

        match (request.module.as_str(), request.action.as_str()) {
            ("system", "health") => RpcResponse::ok(
                id,
                json!({
                    "status": "ok",
                    "protocol_version": PROTOCOL_VERSION,
                    "sidecar_version": env!("CARGO_PKG_VERSION"),
                    "modules": ["laravel-http"],
                }),
            ),
            ("laravel-http", "send_batch") => {
                let parsed: SendBatchPayload = match serde_json::from_value(request.payload) {
                    Ok(payload) => payload,
                    Err(error) => {
                        return RpcResponse::err(
                            id,
                            "INVALID_PAYLOAD",
                            format!("failed to parse send_batch payload: {error}"),
                        );
                    }
                };

                match self
                    .http
                    .send_batch(parsed.requests, parsed.max_concurrency)
                    .await
                {
                    Ok(output) => match serde_json::to_value(output) {
                        Ok(value) => RpcResponse::ok(id, value),
                        Err(error) => RpcResponse::err(
                            id,
                            "SERIALIZATION_ERROR",
                            format!("failed to serialize batch output: {error}"),
                        ),
                    },
                    Err(error) => RpcResponse::err(id, http_error_code(&error), error.to_string()),
                }
            }
            (module, action) => RpcResponse::err(
                id,
                "UNKNOWN_ACTION",
                format!("unsupported module/action `{module}.{action}`"),
            ),
        }
    }
}

fn http_error_code(error: &HttpBridgeError) -> &'static str {
    match error {
        HttpBridgeError::EmptyBatch
        | HttpBridgeError::EmptyKey
        | HttpBridgeError::DuplicateKey(_)
        | HttpBridgeError::InvalidMethod { .. }
        | HttpBridgeError::EmptyUrl { .. }
        | HttpBridgeError::InvalidConcurrency(_) => "INVALID_INPUT",
    }
}
