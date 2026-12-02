//! Standalone example Tokio sidecar hosting the `async-fanout` module on top of
//! the reusable `laravel_rust_bridge_sidecar` runtime library.

mod module;

use std::env;
use std::process::ExitCode;
use std::sync::Arc;
use std::time::Duration;

use laravel_rust_bridge_sidecar::{
    AuthGuard, MAX_LINE_BYTES, ModuleRegistry, ServerConfig, serve_with_config,
};
use module::AsyncFanoutModule;
use serde_json::json;

struct CliConfig {
    listen: String,
    auth_token: Option<String>,
    allow_unauthenticated_network: bool,
    max_connections: usize,
    idle_timeout_ms: u64,
}

impl CliConfig {
    fn parse() -> Result<Self, String> {
        let mut config = Self {
            listen: "tcp://127.0.0.1:7879".to_owned(),
            auth_token: None,
            allow_unauthenticated_network: false,
            max_connections: 256,
            idle_timeout_ms: 60_000,
        };

        let mut args = env::args().skip(1);
        while let Some(arg) = args.next() {
            match arg.as_str() {
                "--listen" => {
                    config.listen = args.next().ok_or_else(|| {
                        "--listen requires a value (e.g. tcp://127.0.0.1:7879)".to_owned()
                    })?;
                }
                "--auth-token-env" => {
                    let var = args
                        .next()
                        .ok_or_else(|| "--auth-token-env requires an env var name".to_owned())?;
                    let token = env::var(&var).map_err(|_| {
                        format!("environment variable `{var}` is not set for --auth-token-env")
                    })?;
                    if token.trim().is_empty() {
                        return Err(format!("environment variable `{var}` cannot be empty"));
                    }
                    config.auth_token = Some(token);
                }
                "--allow-unauthenticated-network" => {
                    config.allow_unauthenticated_network = true;
                }
                "--max-connections" => {
                    let raw = args
                        .next()
                        .ok_or_else(|| "--max-connections requires an integer".to_owned())?;
                    let parsed = raw
                        .parse::<usize>()
                        .map_err(|_| format!("invalid --max-connections value: {raw}"))?;
                    if parsed == 0 {
                        return Err("--max-connections must be >= 1".to_owned());
                    }
                    config.max_connections = parsed;
                }
                "--idle-timeout-ms" => {
                    let raw = args
                        .next()
                        .ok_or_else(|| "--idle-timeout-ms requires milliseconds".to_owned())?;
                    config.idle_timeout_ms = raw
                        .parse::<u64>()
                        .map_err(|_| format!("invalid --idle-timeout-ms value: {raw}"))?;
                }
                "--help" | "-h" => {
                    println!(
                        "Usage: laravel-rust-async-fanout-sidecar [OPTIONS]\n\
                         Options:\n\
                           --listen <tcp://127.0.0.1:7879 | unix:///path.sock>\n\
                           --auth-token-env <ENV_VAR_NAME>\n\
                           --allow-unauthenticated-network\n\
                           --max-connections <256>\n\
                           --idle-timeout-ms <60000>"
                    );
                    std::process::exit(0);
                }
                unknown => return Err(format!("unknown argument: {unknown}")),
            }
        }

        Ok(config)
    }
}

#[tokio::main]
async fn main() -> ExitCode {
    let config = match CliConfig::parse() {
        Ok(cfg) => cfg,
        Err(message) => {
            eprintln!("error: {message}");
            return ExitCode::from(2);
        }
    };

    let auth = match config.auth_token {
        Some(token) => AuthGuard::with_token(token),
        None => AuthGuard::disabled(),
    };

    let security_summary = json!({
        "max_connections": config.max_connections,
        "max_frame_bytes": MAX_LINE_BYTES,
    });

    let registry =
        Arc::new(ModuleRegistry::new(auth, security_summary).register(AsyncFanoutModule));
    let server_config = ServerConfig {
        listen: config.listen,
        allow_unauthenticated_network: config.allow_unauthenticated_network,
        max_connections: config.max_connections,
        idle_timeout: Duration::from_millis(config.idle_timeout_ms.max(1_000)),
    };

    match serve_with_config(&server_config, registry).await {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("sidecar error: {error}");
            ExitCode::FAILURE
        }
    }
}
