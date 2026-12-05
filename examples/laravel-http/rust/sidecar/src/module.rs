//! Sidecar plugin adapter for the first-party `laravel-rust` HTTP client crate.

use bridge_laravel_http::{HttpBatchItem, HttpBridgeError, LaravelHttpBridge};
use serde::Deserialize;
use serde_json::Value;

use laravel_rust_bridge_sidecar::{ModuleFuture, RpcError, SidecarModule};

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
        Box::pin(async move {
            match action {
                "send_batch" => {
                    let parsed: SendBatchPayload =
                        serde_json::from_value(payload).map_err(|error| RpcError {
                            code: "INVALID_PAYLOAD".to_owned(),
                            message: format!("failed to parse send_batch payload: {error}"),
                        })?;

                    let output = self
                        .bridge
                        .send_batch(parsed.requests, parsed.max_concurrency)
                        .await
                        .map_err(|error| RpcError {
                            code: http_error_code(&error).to_owned(),
                            message: error.to_string(),
                        })?;

                    serde_json::to_value(output).map_err(|error| RpcError {
                        code: "SERIALIZATION_ERROR".to_owned(),
                        message: format!("failed to serialize batch output: {error}"),
                    })
                }
                unknown => Err(RpcError {
                    code: "UNKNOWN_ACTION".to_owned(),
                    message: format!("unsupported action `laravel-http.{unknown}`"),
                }),
            }
        })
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
mod tests;
