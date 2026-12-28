//! Sidecar plugin adapter for `bridge-async-fanout` (100,000+ concurrent Tokio tasks).
//!
//! One job budget (a Tokio semaphore) is shared by every connection: a call takes one permit for each job before
//! it starts, and gives them back when its report is ready. So the limit holds for the whole process, not for one
//! connection alone.

use std::sync::Arc;

use bridge_async_fanout::{FanoutError, MAX_DELAY_MS, MAX_JOBS, run_simulated_io_jobs};
use serde::Deserialize;
use serde_json::Value;
use tokio::sync::Semaphore;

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

/// Default number of simulated jobs that may run at the same time in one sidecar process, over all connections.
pub const DEFAULT_MAX_INFLIGHT_JOBS: usize = 500_000;

/// The `async-fanout` module. Clones share one job budget.
#[derive(Debug, Clone)]
pub struct AsyncFanoutModule {
    jobs: Arc<Semaphore>,
    max_inflight_jobs: usize,
}

impl AsyncFanoutModule {
    /// A module that lets at most `max_inflight_jobs` jobs (at least 1) run at the same time.
    #[must_use]
    pub fn new(max_inflight_jobs: usize) -> Self {
        let max_inflight_jobs = max_inflight_jobs.clamp(1, Semaphore::MAX_PERMITS);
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
mod budget_tests;
#[cfg(test)]
mod tests;
