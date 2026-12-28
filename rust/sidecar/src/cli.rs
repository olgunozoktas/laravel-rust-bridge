//! Command-line options that every sidecar binary shares, and the Tokio runtime that they start.
//!
//! A binary keeps its own options and hands each other flag to [`CommonOptions::accept`]. The parser reads the
//! arguments and the environment through parameters, so a test can call it without a process.

use std::fmt;
use std::io;
use std::time::Duration;

use crate::auth::AuthGuard;
use crate::server::ServerConfig;

/// Tokio worker threads when neither `--worker-threads` nor `TOKIO_WORKER_THREADS` names a count.
///
/// The sidecar work is I/O and short JSON frames: two workers keep 3 threads in place of one per core. On a 14-core
/// Mac the idle sidecar fell from 15 threads to 3, and its idle RSS from 2.5 MB to 2.1 MB, with the same round trip.
pub const DEFAULT_WORKER_THREADS: usize = 2;

/// Largest accepted `--worker-threads` value.
pub const MAX_WORKER_THREADS: usize = 1_024;

/// Help lines of the shared options, for a binary's `--help` text.
pub const COMMON_USAGE: &str = "  --auth-token-env <ENV_VAR_NAME>\n  \
     --allow-unauthenticated-network\n  \
     --max-connections <256>\n  \
     --idle-timeout-ms <60000>\n  \
     --worker-threads <2> (default: TOKIO_WORKER_THREADS, else 2)";

/// The options that every sidecar binary accepts.
#[derive(Clone, PartialEq, Eq)]
pub struct CommonOptions {
    pub listen: String,
    pub auth_token: Option<String>,
    pub allow_unauthenticated_network: bool,
    pub max_connections: usize,
    pub idle_timeout_ms: u64,
    pub worker_threads: usize,
}

impl fmt::Debug for CommonOptions {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CommonOptions")
            .field("listen", &self.listen)
            .field(
                "auth_token",
                &self.auth_token.as_ref().map(|_| "[REDACTED]"),
            )
            .field(
                "allow_unauthenticated_network",
                &self.allow_unauthenticated_network,
            )
            .field("max_connections", &self.max_connections)
            .field("idle_timeout_ms", &self.idle_timeout_ms)
            .field("worker_threads", &self.worker_threads)
            .finish()
    }
}

impl CommonOptions {
    /// Returns the defaults with `default_listen` as the address. `env` reads an environment variable; the
    /// worker count comes from `TOKIO_WORKER_THREADS` when it holds a valid count.
    #[must_use]
    pub fn new(default_listen: &str, env: &dyn Fn(&str) -> Option<String>) -> Self {
        let worker_threads = env("TOKIO_WORKER_THREADS")
            .and_then(|raw| parse_worker_threads(&raw).ok())
            .unwrap_or(DEFAULT_WORKER_THREADS);

        Self {
            listen: default_listen.to_owned(),
            auth_token: None,
            allow_unauthenticated_network: false,
            max_connections: 256,
            idle_timeout_ms: 60_000,
            worker_threads,
        }
    }

    /// Reads one shared flag and its value from `args`.
    ///
    /// Returns `Ok(true)` when `flag` is a shared option, and `Ok(false)` when the binary must handle it.
    ///
    /// # Errors
    ///
    /// Returns a message for a missing or invalid value.
    pub fn accept(
        &mut self,
        flag: &str,
        args: &mut dyn Iterator<Item = String>,
        env: &dyn Fn(&str) -> Option<String>,
    ) -> Result<bool, String> {
        match flag {
            "--listen" => {
                self.listen = next_value(
                    args,
                    "--listen requires a value (e.g. tcp://127.0.0.1:7879)",
                )?;
            }
            "--auth-token-env" => {
                let var = next_value(args, "--auth-token-env requires an env var name")?;
                let token = env(&var).ok_or_else(|| {
                    format!("environment variable `{var}` is not set for --auth-token-env")
                })?;
                if token.trim().is_empty() {
                    return Err(format!("environment variable `{var}` cannot be empty"));
                }
                self.auth_token = Some(token);
            }
            "--allow-unauthenticated-network" => self.allow_unauthenticated_network = true,
            "--max-connections" => {
                let raw = next_value(args, "--max-connections requires an integer")?;
                let parsed = raw
                    .parse::<usize>()
                    .map_err(|_| format!("invalid --max-connections value: {raw}"))?;
                if parsed == 0 {
                    return Err("--max-connections must be >= 1".to_owned());
                }
                self.max_connections = parsed;
            }
            "--idle-timeout-ms" => {
                let raw = next_value(args, "--idle-timeout-ms requires milliseconds")?;
                self.idle_timeout_ms = raw
                    .parse::<u64>()
                    .map_err(|_| format!("invalid --idle-timeout-ms value: {raw}"))?;
            }
            "--worker-threads" => {
                let raw = next_value(args, "--worker-threads requires an integer")?;
                self.worker_threads = parse_worker_threads(&raw)?;
            }
            _ => return Ok(false),
        }

        Ok(true)
    }

    /// The listener settings for [`crate::serve_with_config`]. The idle timeout is at least one second.
    #[must_use]
    pub fn server_config(&self) -> ServerConfig {
        ServerConfig {
            listen: self.listen.clone(),
            allow_unauthenticated_network: self.allow_unauthenticated_network,
            max_connections: self.max_connections,
            idle_timeout: Duration::from_millis(self.idle_timeout_ms.max(1_000)),
            max_response_bytes: crate::server::DEFAULT_MAX_RESPONSE_BYTES,
        }
    }

    /// The token check for the registry: disabled when no `--auth-token-env` was given.
    #[must_use]
    pub fn auth_guard(&self) -> AuthGuard {
        match &self.auth_token {
            Some(token) => AuthGuard::with_token(token.clone()),
            None => AuthGuard::disabled(),
        }
    }

    /// Builds the multi-thread Tokio runtime with `worker_threads` workers.
    ///
    /// # Errors
    ///
    /// Returns the error of the runtime builder.
    pub fn build_runtime(&self) -> io::Result<tokio::runtime::Runtime> {
        tokio::runtime::Builder::new_multi_thread()
            .worker_threads(self.worker_threads)
            .enable_all()
            .build()
    }
}

fn next_value(args: &mut dyn Iterator<Item = String>, message: &str) -> Result<String, String> {
    args.next().ok_or_else(|| message.to_owned())
}

fn parse_worker_threads(raw: &str) -> Result<usize, String> {
    match raw.trim().parse::<usize>() {
        Ok(count) if (1..=MAX_WORKER_THREADS).contains(&count) => Ok(count),
        _ => Err(format!(
            "invalid --worker-threads value: {raw} (expected 1 to {MAX_WORKER_THREADS})"
        )),
    }
}

#[cfg(test)]
mod tests;
