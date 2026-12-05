//! Sidecar plugin adapter for `bridge-async-fanout` (100,000+ concurrent Tokio tasks).

use bridge_async_fanout::{FanoutError, run_simulated_io_jobs};
use serde::Deserialize;
use serde_json::Value;

use laravel_rust_bridge_sidecar::{ModuleFuture, RpcError, SidecarModule};

#[derive(Debug, Deserialize)]
struct SimulatedJobsPayload {
    count: usize,
    #[serde(default = "default_delay_ms")]
    delay_ms: u64,
}

fn default_delay_ms() -> u64 {
    1_000
}

#[derive(Debug, Default)]
pub struct AsyncFanoutModule;

impl SidecarModule for AsyncFanoutModule {
    fn name(&self) -> &'static str {
        "async-fanout"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["run_simulated_jobs"]
    }

    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move {
            match action {
                "run_simulated_jobs" => {
                    let parsed: SimulatedJobsPayload =
                        serde_json::from_value(payload).map_err(|error| RpcError {
                            code: "INVALID_PAYLOAD".to_owned(),
                            message: format!("failed to parse run_simulated_jobs payload: {error}"),
                        })?;

                    let report = run_simulated_io_jobs(parsed.count, parsed.delay_ms)
                        .await
                        .map_err(|error| RpcError {
                            code: fanout_error_code(&error).to_owned(),
                            message: error.to_string(),
                        })?;

                    serde_json::to_value(report).map_err(|error| RpcError {
                        code: "SERIALIZATION_ERROR".to_owned(),
                        message: format!("failed to serialize fanout report: {error}"),
                    })
                }
                unknown => Err(RpcError {
                    code: "UNKNOWN_ACTION".to_owned(),
                    message: format!("unsupported action `async-fanout.{unknown}`"),
                }),
            }
        })
    }
}

fn fanout_error_code(error: &FanoutError) -> &'static str {
    match error {
        FanoutError::InvalidCount(_) | FanoutError::InvalidDelay(_) => "INVALID_INPUT",
        FanoutError::TaskJoin(_) => "RUNTIME_ERROR",
    }
}

#[cfg(test)]
mod tests;
