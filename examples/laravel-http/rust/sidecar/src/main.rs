//! Standalone example Tokio sidecar hosting the first-party `laravel-rust` HTTP client module
//! on top of the reusable `laravel_rust_bridge_sidecar` runtime library.

mod module;

use std::env;
use std::process::ExitCode;
use std::sync::Arc;

use bridge_laravel_http::{
    DEFAULT_MAX_BATCH_TIMEOUT_MS, DEFAULT_MAX_RESPONSE_BODY_BYTES,
    DEFAULT_MAX_RESPONSE_HEADERS_BYTES, DEFAULT_MAX_TOTAL_RESPONSE_BYTES, LaravelHttpBridge,
    MAX_BATCH_TIMEOUT_MS, MAX_ITEM_TIMEOUT_MS, OutboundHttpPolicy,
};
use laravel_rust_bridge_sidecar::{
    COMMON_USAGE, CommonOptions, MAX_LINE_BYTES, ModuleRegistry, serve_with_config,
};
use module::LaravelHttpModule;
use serde_json::json;

/// The options of this binary. `common.auth_token` is redacted in `Debug`.
#[derive(Debug, PartialEq, Eq)]
struct CliConfig {
    common: CommonOptions,
    timeout_ms: u64,
    connect_timeout_ms: u64,
    user_agent: String,
    block_private_networks: bool,
    allowed_hosts: Vec<String>,
    max_response_body_bytes: usize,
    max_response_headers_bytes: usize,
    max_total_response_bytes: usize,
    max_batch_timeout_ms: u64,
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
        common: CommonOptions::new("tcp://127.0.0.1:7878", env),
        timeout_ms: 30_000,
        connect_timeout_ms: 10_000,
        user_agent: format!("LaravelRustBridge/{}", env!("CARGO_PKG_VERSION")),
        block_private_networks: false,
        allowed_hosts: Vec::new(),
        max_response_body_bytes: DEFAULT_MAX_RESPONSE_BODY_BYTES,
        max_response_headers_bytes: DEFAULT_MAX_RESPONSE_HEADERS_BYTES,
        max_total_response_bytes: DEFAULT_MAX_TOTAL_RESPONSE_BYTES,
        max_batch_timeout_ms: DEFAULT_MAX_BATCH_TIMEOUT_MS,
    };
    let mut args = args.into_iter();

    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--help" | "-h" => return Ok(Command::Help),
            "--timeout-ms" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--timeout-ms requires a value".to_owned())?;
                let parsed = raw
                    .parse::<u64>()
                    .map_err(|_| format!("invalid --timeout-ms value: {raw}"))?;
                if !(1..=MAX_ITEM_TIMEOUT_MS).contains(&parsed) {
                    return Err(format!(
                        "invalid --timeout-ms value: {raw} (expected 1 to {MAX_ITEM_TIMEOUT_MS})"
                    ));
                }
                config.timeout_ms = parsed;
            }
            "--connect-timeout-ms" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--connect-timeout-ms requires a value".to_owned())?;
                let parsed = raw
                    .parse::<u64>()
                    .map_err(|_| format!("invalid --connect-timeout-ms value: {raw}"))?;
                if !(1..=MAX_ITEM_TIMEOUT_MS).contains(&parsed) {
                    return Err(format!(
                        "invalid --connect-timeout-ms value: {raw} (expected 1 to {MAX_ITEM_TIMEOUT_MS})"
                    ));
                }
                config.connect_timeout_ms = parsed;
            }
            "--user-agent" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--user-agent requires a value".to_owned())?;
                if let Err(reason) = OutboundHttpPolicy::validate_header_value("user-agent", &raw) {
                    return Err(format!("invalid --user-agent value: {reason}"));
                }
                config.user_agent = raw;
            }
            "--block-private-networks" => config.block_private_networks = true,
            "--allowed-hosts" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--allowed-hosts requires comma-separated hosts".to_owned())?;
                let mut parsed = Vec::new();
                for entry in raw.split(',') {
                    let trimmed = entry.trim();
                    if trimmed.is_empty() {
                        continue;
                    }
                    if !bridge_laravel_http::is_valid_host_pattern(trimmed) {
                        return Err(format!(
                            "invalid host pattern in --allowed-hosts: `{trimmed}`"
                        ));
                    }
                    parsed.push(trimmed.to_owned());
                }
                if parsed.is_empty() {
                    return Err(
                        "--allowed-hosts must contain at least one valid host pattern".to_owned(),
                    );
                }
                config.allowed_hosts = parsed;
            }
            "--max-response-bytes" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--max-response-bytes requires a byte count".to_owned())?;
                config.max_response_body_bytes = raw
                    .parse::<usize>()
                    .ok()
                    .filter(|bytes| *bytes > 0)
                    .ok_or_else(|| {
                        format!(
                            "invalid --max-response-bytes value: {raw} (expected a byte count above 0)"
                        )
                    })?;
            }
            "--max-response-headers-bytes" => {
                let raw = args.next().ok_or_else(|| {
                    "--max-response-headers-bytes requires a byte count".to_owned()
                })?;
                config.max_response_headers_bytes = raw
                    .parse::<usize>()
                    .ok()
                    .filter(|bytes| *bytes > 0)
                    .ok_or_else(|| {
                        format!(
                            "invalid --max-response-headers-bytes value: {raw} (expected a byte count above 0)"
                        )
                    })?;
            }
            "--max-total-response-bytes" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--max-total-response-bytes requires a byte count".to_owned())?;
                config.max_total_response_bytes = raw
                    .parse::<usize>()
                    .ok()
                    .filter(|bytes| *bytes > 0)
                    .ok_or_else(|| {
                        format!(
                            "invalid --max-total-response-bytes value: {raw} (expected a byte count above 0)"
                        )
                    })?;
            }
            "--max-batch-timeout-ms" => {
                let raw = args
                    .next()
                    .ok_or_else(|| "--max-batch-timeout-ms requires a value".to_owned())?;
                let parsed = raw
                    .parse::<u64>()
                    .map_err(|_| format!("invalid --max-batch-timeout-ms value: {raw}"))?;
                if !(1..=MAX_BATCH_TIMEOUT_MS).contains(&parsed) {
                    return Err(format!(
                        "invalid --max-batch-timeout-ms value: {raw} (expected 1 to {MAX_BATCH_TIMEOUT_MS})"
                    ));
                }
                config.max_batch_timeout_ms = parsed;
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
    let config = match parse_args(env::args().skip(1), &|name| env::var(name).ok()) {
        Ok(Command::Run(config)) => config,
        Ok(Command::Help) => {
            println!(
                "Usage: laravel-rust-http-sidecar [OPTIONS]\nOptions:\n  \
                 --listen <tcp://127.0.0.1:7878 | unix:///path.sock>\n  \
                 --timeout-ms <30000>\n  \
                 --connect-timeout-ms <10000>\n  \
                 --user-agent <NAME>\n  \
                 --block-private-networks\n  \
                 --allowed-hosts <api.example.com,*.trusted.test>\n  \
                 --max-response-bytes <8388608>\n  \
                 --max-response-headers-bytes <65536>\n  \
                 --max-total-response-bytes <268435456>\n  \
                 --max-batch-timeout-ms <300000>\n{COMMON_USAGE}"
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

    match runtime.block_on(run(config)) {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("sidecar error: {error}");
            ExitCode::FAILURE
        }
    }
}

/// Builds the HTTP module inside the runtime and serves until a stop signal.
async fn run(mut config: CliConfig) -> std::io::Result<()> {
    let policy = OutboundHttpPolicy {
        block_private_networks: config.block_private_networks,
        allowed_hosts: config.allowed_hosts.clone(),
        max_response_body_bytes: config.max_response_body_bytes,
        max_response_headers_bytes: config.max_response_headers_bytes,
        max_total_response_bytes: config.max_total_response_bytes,
        max_batch_timeout_ms: config.max_batch_timeout_ms,
        ..OutboundHttpPolicy::default()
    };

    let http = LaravelHttpBridge::with_policy(
        config.timeout_ms,
        config.connect_timeout_ms,
        &config.user_agent,
        policy,
    );

    let security_summary = json!({
        "block_private_networks": config.block_private_networks,
        "allowed_hosts_count": config.allowed_hosts.len(),
        "max_response_body_bytes": config.max_response_body_bytes,
        "max_response_headers_bytes": config.max_response_headers_bytes,
        "max_total_response_bytes": config.max_total_response_bytes,
        "max_batch_timeout_ms": config.max_batch_timeout_ms,
        "max_connections": config.common.max_connections,
        "max_frame_bytes": MAX_LINE_BYTES,
        "max_frame_response_bytes": config.common.max_response_bytes,
        "worker_threads": config.common.worker_threads,
    });

    let registry = Arc::new(
        ModuleRegistry::new(config.common.take_auth_guard(), security_summary).register(
            LaravelHttpModule::with_max_response_bytes(http, config.common.max_response_bytes),
        ),
    );

    serve_with_config(&config.common.server_config(), registry).await
}

#[cfg(test)]
mod cli_tests;
