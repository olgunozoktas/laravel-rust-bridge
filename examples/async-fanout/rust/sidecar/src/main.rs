//! Standalone example Tokio sidecar hosting the `async-fanout` module on top of
//! the reusable `laravel_rust_bridge_sidecar` runtime library.

mod module;

use std::env;
use std::process::ExitCode;
use std::sync::Arc;

use laravel_rust_bridge_sidecar::{
    COMMON_USAGE, CommonOptions, MAX_LINE_BYTES, ModuleRegistry, serve_with_config,
};
use module::{AsyncFanoutModule, DEFAULT_MAX_INFLIGHT_JOBS};
use serde_json::json;

/// Highest value of `--max-inflight-jobs` (about 3.5 GB of task memory at about 350 bytes for each job).
const MAX_INFLIGHT_JOBS_LIMIT: usize = 10_000_000;

/// The options of this binary. `common.auth_token` is redacted in `Debug`.
#[derive(Debug, PartialEq, Eq)]
struct CliConfig {
    common: CommonOptions,
    max_inflight_jobs: usize,
}

/// What the command line asks for.
#[derive(Debug, PartialEq, Eq)]
enum Command {
    Run(CliConfig),
    Help,
}

/// Parses the arguments after the program name. `env` reads an environment variable.
fn parse_args(
    args: impl IntoIterator<Item = String>,
    env: &dyn Fn(&str) -> Option<String>,
) -> Result<Command, String> {
    let mut config = CliConfig {
        common: CommonOptions::new("tcp://127.0.0.1:7879", env),
        max_inflight_jobs: DEFAULT_MAX_INFLIGHT_JOBS,
    };
    let mut args = args.into_iter();

    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--help" | "-h" => return Ok(Command::Help),
            "--max-inflight-jobs" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--max-inflight-jobs requires a job count".to_owned())?;
                config.max_inflight_jobs = raw
                    .parse::<usize>()
                    .ok()
                    .filter(|value| (1..=MAX_INFLIGHT_JOBS_LIMIT).contains(value))
                    .ok_or_else(|| {
                        format!(
                            "invalid --max-inflight-jobs value: {raw} (expected 1 to {MAX_INFLIGHT_JOBS_LIMIT})"
                        )
                    })?;
            }
            other => {
                if !config.common.accept(other, &mut args, env)? {
                    return Err(format!("unknown argument: {other}"));
                }
            }
        }
    }

    Ok(Command::Run(config))
}

fn main() -> ExitCode {
    let mut config = match parse_args(env::args().skip(1), &|name| env::var(name).ok()) {
        Ok(Command::Run(config)) => config,
        Ok(Command::Help) => {
            println!(
                "Usage: laravel-rust-async-fanout-sidecar [OPTIONS]\nOptions:\n  \
                 --listen <tcp://127.0.0.1:7879 | unix:///path.sock>\n  \
                 --max-inflight-jobs <{DEFAULT_MAX_INFLIGHT_JOBS}>\n{COMMON_USAGE}"
            );
            return ExitCode::SUCCESS;
        }
        Err(message) => {
            eprintln!("error: {message}");
            return ExitCode::from(2);
        }
    };

    let runtime = match config.common.build_runtime() {
        Ok(runtime) => runtime,
        Err(error) => {
            eprintln!("sidecar error: cannot start the Tokio runtime: {error}");
            return ExitCode::FAILURE;
        }
    };

    let security_summary = json!({
        "max_connections": config.common.max_connections,
        "max_frame_bytes": MAX_LINE_BYTES,
        "max_frame_response_bytes": config.common.max_response_bytes,
        "worker_threads": config.common.worker_threads,
        "max_inflight_jobs": config.max_inflight_jobs,
    });
    let registry = Arc::new(
        ModuleRegistry::new(config.common.take_auth_guard(), security_summary)
            .register(AsyncFanoutModule::new(config.max_inflight_jobs)),
    );

    match runtime.block_on(serve_with_config(&config.common.server_config(), registry)) {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("sidecar error: {error}");
            ExitCode::FAILURE
        }
    }
}

#[cfg(test)]
mod cli_tests;
