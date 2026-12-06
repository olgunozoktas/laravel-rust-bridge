//! Sidecar plugin adapter for the first-party `laravel-rust` HTTP client crate.

use bridge_laravel_http::{HttpBatchItem, HttpBridgeError, LaravelHttpBridge};
use serde::Deserialize;
use serde_json::Value;

use laravel_rust_bridge_sidecar::{
    HeldModuleFuture, ModuleFuture, ReplyHold, RpcError, SidecarModule,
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
