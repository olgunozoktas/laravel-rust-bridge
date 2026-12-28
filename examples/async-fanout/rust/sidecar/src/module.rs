//! Sidecar plugin adapter for `bridge-async-fanout` (100,000+ concurrent Tokio tasks).
//!
//! One job budget (a Tokio semaphore) is shared by every connection: a call takes one permit for each job before
//! it starts, and gives them back when its report is ready. So the limit holds for the whole process, not for one
//! connection alone.

use std::sync::Arc;

use bridge_async_fanout::{
    FanoutError, FanoutReport, MAX_DELAY_MS, MAX_JOBS, run_simulated_io_jobs,
};
use serde::Deserialize;
use serde_json::Value;
use serde_json::value::RawValue;
use tokio::sync::Semaphore;

use laravel_rust_bridge_sidecar::{
    HeldRawModuleFuture, ModuleFuture, RawModuleFuture, RpcError, SidecarModule,
};

#[derive(Debug, Deserialize)]
struct SimulatedJobsPayload {
    count: usize,
    #[serde(default = "default_delay_ms")]
    delay_ms: u64,
}

fn default_delay_ms() -> u64 {
    1_000
}

/// Default number of simulated jobs that may run at the same time in one sidecar process, over all connections.
pub const DEFAULT_MAX_INFLIGHT_JOBS: usize = 500_000;

/// Highest value of `--max-inflight-jobs` (about 3.5 GB of task memory at about 350 bytes for each job).
pub const MAX_INFLIGHT_JOBS_LIMIT: usize = 10_000_000;

/// Clamps `max_inflight_jobs` to `[1, 10_000_000]` (formally verified by AnTT).
///
/// @antt ensures: result >= 1 && result <= 10000000
#[must_use]
pub const fn clamp_max_inflight_jobs(requested: usize) -> usize {
    if requested < 1 {
        1
    } else if requested > 10_000_000 {
        10_000_000
    } else {
        requested
    }
}

const _: () = assert!(MAX_INFLIGHT_JOBS_LIMIT == 10_000_000);

/// The `async-fanout` module. Clones share one job budget.
#[derive(Debug, Clone)]
pub struct AsyncFanoutModule {
    jobs: Arc<Semaphore>,
    max_inflight_jobs: usize,
}

impl AsyncFanoutModule {
    /// A module that lets at most `max_inflight_jobs` jobs (clamped to `1..=MAX_INFLIGHT_JOBS_LIMIT`)
    /// run at the same time.
    #[must_use]
    pub fn new(max_inflight_jobs: usize) -> Self {
        let max_inflight_jobs =
            clamp_max_inflight_jobs(max_inflight_jobs).min(Semaphore::MAX_PERMITS);
        Self {
            jobs: Arc::new(Semaphore::new(max_inflight_jobs)),
            max_inflight_jobs,
        }
    }

    /// The number of jobs that can start now.
    #[cfg(test)]
    fn free_jobs(&self) -> usize {
        self.jobs.available_permits()
    }

    /// Takes `count` permits, or says why the call cannot run now. A count out of the core's range is left to the
    /// core, which refuses it with its own message.
    fn reserve(&self, count: usize) -> Result<Option<tokio::sync::OwnedSemaphorePermit>, RpcError> {
        if count == 0 || count > MAX_JOBS {
            return Ok(None);
        }
        if count > self.max_inflight_jobs {
            return Err(RpcError {
                code: "INVALID_INPUT".to_owned(),
                message: format!(
                    "job count {count} exceeds the sidecar limit of {} jobs in flight (--max-inflight-jobs)",
                    self.max_inflight_jobs
                ),
            });
        }
        // `count` is at most MAX_JOBS here, so it fits in a u32.
        let permits = u32::try_from(count).unwrap_or(u32::MAX);
        Arc::clone(&self.jobs)
            .try_acquire_many_owned(permits)
            .map(Some)
            .map_err(|_| RpcError {
                code: "BUSY".to_owned(),
                message: format!(
                    "the sidecar has {} of {} job slots free; {count} jobs do not fit now, try again later",
                    self.jobs.available_permits(),
                    self.max_inflight_jobs
                ),
            })
    }

    async fn execute_parsed(&self, parsed: SimulatedJobsPayload) -> Result<FanoutReport, RpcError> {
        if parsed.delay_ms == 0 || parsed.delay_ms > MAX_DELAY_MS {
            return Err(RpcError {
                code: "INVALID_INPUT".to_owned(),
                message: FanoutError::InvalidDelay(parsed.delay_ms).to_string(),
            });
        }

        let permits = self.reserve(parsed.count)?;
        let report = run_simulated_io_jobs(parsed.count, parsed.delay_ms)
            .await
            .map_err(|error| RpcError {
                code: fanout_error_code(&error).to_owned(),
                message: error.to_string(),
            })?;
        drop(permits);

        Ok(report)
    }

    async fn run_raw(&self, action: &str, payload: &RawValue) -> Result<Box<RawValue>, RpcError> {
        if action != "run_simulated_jobs" {
            return Err(RpcError {
                code: "UNKNOWN_ACTION".to_owned(),
                message: format!("unsupported action `async-fanout.{action}`"),
            });
        }

        let parsed: SimulatedJobsPayload =
            serde_json::from_str(payload.get()).map_err(|error| RpcError {
                code: "INVALID_PAYLOAD".to_owned(),
                message: format!("failed to parse run_simulated_jobs payload: {error}"),
            })?;

        let report = self.execute_parsed(parsed).await?;

        serde_json::value::to_raw_value(&report).map_err(|error| RpcError {
            code: "SERIALIZATION_ERROR".to_owned(),
            message: format!("failed to serialize fanout report: {error}"),
        })
    }
}

impl Default for AsyncFanoutModule {
    fn default() -> Self {
        Self::new(DEFAULT_MAX_INFLIGHT_JOBS)
    }
}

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

                    let report = self.execute_parsed(parsed).await?;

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

    /// Zero-DOM fast path: parses `SimulatedJobsPayload` directly from raw JSON and serializes
    /// `FanoutReport` straight into `Box<RawValue>`, eliminating intermediate `serde_json::Value` DOM trees.
    fn handle_raw<'a>(&'a self, action: &'a str, payload: &'a RawValue) -> RawModuleFuture<'a> {
        Box::pin(self.run_raw(action, payload))
    }

    /// Server hot-path raw-JSON handler opting `async-fanout` into zero-DOM NDJSON framing.
    fn handle_raw_held<'a>(
        &'a self,
        action: &'a str,
        payload: &'a RawValue,
    ) -> Option<HeldRawModuleFuture<'a>> {
        Some(Box::pin(async move {
            (self.run_raw(action, payload).await, None)
        }))
    }
}

fn fanout_error_code(error: &FanoutError) -> &'static str {
    match error {
        FanoutError::InvalidCount(_) | FanoutError::InvalidDelay(_) => "INVALID_INPUT",
        FanoutError::TaskJoin(_) => "RUNTIME_ERROR",
    }
}

#[cfg(test)]
mod budget_tests;
#[cfg(test)]
mod tests;
