//! Bundled long-lived Tokio sidecar CLI hosting the reference Rust modules for Laravel 13.
//!
//! Third-party packages can build their own standalone sidecar binaries by importing the
//! `laravel_rust_bridge_sidecar` library target and registering their own `SidecarModule` plugins.

use std::env;
use std::fmt;
use std::process::ExitCode;
use std::sync::Arc;
use std::time::Duration;

use bridge_laravel_http::{DEFAULT_MAX_RESPONSE_BODY_BYTES, LaravelHttpBridge, OutboundHttpPolicy};
use laravel_rust_bridge_sidecar::modules::async_fanout::AsyncFanoutModule;
use laravel_rust_bridge_sidecar::modules::laravel_http::LaravelHttpModule;
use laravel_rust_bridge_sidecar::{
    AuthGuard, MAX_LINE_BYTES, ModuleRegistry, ServerConfig, serve_with_config,
};
use serde_json::json;

struct CliConfig {
    listen: String,
    timeout_ms: u64,
    connect_timeout_ms: u64,
    user_agent: String,
    auth_token: Option<String>,
    allow_unauthenticated_network: bool,
    block_private_networks: bool,
    allowed_hosts: Vec<String>,
    max_response_body_bytes: usize,
    max_connections: usize,
    idle_timeout_ms: u64,
}

impl fmt::Debug for CliConfig {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CliConfig")
            .field("listen", &self.listen)
            .field("timeout_ms", &self.timeout_ms)
            .field("connect_timeout_ms", &self.connect_timeout_ms)
            .field("user_agent", &self.user_agent)
            .field(
                "auth_token",
                &self.auth_token.as_ref().map(|_| "[REDACTED]"),
            )
            .field(
                "allow_unauthenticated_network",
                &self.allow_unauthenticated_network,
            )
            .field("block_private_networks", &self.block_private_networks)
            .field("allowed_hosts", &self.allowed_hosts)
            .field("max_response_body_bytes", &self.max_response_body_bytes)
            .field("max_connections", &self.max_connections)
            .field("idle_timeout_ms", &self.idle_timeout_ms)
            .finish()
    }
}

impl CliConfig {
    fn parse() -> Result<Self, String> {
        let mut config = Self {
            listen: "tcp://127.0.0.1:7878".to_owned(),
            timeout_ms: 30_000,
            connect_timeout_ms: 10_000,
            user_agent: format!("LaravelRustBridge/{}", env!("CARGO_PKG_VERSION")),
            auth_token: None,
            allow_unauthenticated_network: false,
            block_private_networks: false,
            allowed_hosts: Vec::new(),
            max_response_body_bytes: DEFAULT_MAX_RESPONSE_BODY_BYTES,
            max_connections: 256,
            idle_timeout_ms: 60_000,
        };

        let mut args = env::args().skip(1);
        while let Some(arg) = args.next() {
            match arg.as_str() {
                "--listen" => {
                    config.listen = args.next().ok_or_else(|| {
                        "--listen requires a value (e.g. tcp://127.0.0.1:7878)".to_owned()
                    })?;
                }
                "--timeout-ms" => {
                    let raw = args
                        .next()
                        .ok_or_else(|| "--timeout-ms requires a value".to_owned())?;
                    config.timeout_ms = raw
                        .parse::<u64>()
                        .map_err(|_| format!("invalid --timeout-ms value: {raw}"))?;
                }
                "--connect-timeout-ms" => {
                    let raw = args
                        .next()
                        .ok_or_else(|| "--connect-timeout-ms requires a value".to_owned())?;
                    config.connect_timeout_ms = raw
                        .parse::<u64>()
                        .map_err(|_| format!("invalid --connect-timeout-ms value: {raw}"))?;
                }
                "--user-agent" => {
                    config.user_agent = args
                        .next()
                        .ok_or_else(|| "--user-agent requires a value".to_owned())?;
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
                "--block-private-networks" => {
                    config.block_private_networks = true;
                }
                "--allowed-hosts" => {
                    let raw = args.next().ok_or_else(|| {
                        "--allowed-hosts requires comma-separated hosts".to_owned()
                    })?;
                    config.allowed_hosts = raw
                        .split(',')
                        .map(|h| h.trim().to_owned())
                        .filter(|h| !h.is_empty())
                        .collect();
                }
                "--max-response-bytes" => {
                    let raw = args
                        .next()
                        .ok_or_else(|| "--max-response-bytes requires a byte count".to_owned())?;
                    config.max_response_body_bytes = raw
                        .parse::<usize>()
                        .map_err(|_| format!("invalid --max-response-bytes value: {raw}"))?;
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
                        "Usage: laravel-rust-bridge-sidecar [OPTIONS]\n\
                         Options:\n\
                           --listen <tcp://127.0.0.1:7878 | unix:///path.sock>\n\
                           --timeout-ms <30000>\n\
                           --connect-timeout-ms <10000>\n\
                           --user-agent <NAME>\n\
                           --auth-token-env <ENV_VAR_NAME>\n\
                           --allow-unauthenticated-network\n\
                           --block-private-networks\n\
                           --allowed-hosts <api.example.com,*.trusted.test>\n\
                           --max-response-bytes <8388608>\n\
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

    let policy = OutboundHttpPolicy {
        block_private_networks: config.block_private_networks,
        allowed_hosts: config.allowed_hosts.clone(),
        max_response_body_bytes: config.max_response_body_bytes,
        ..OutboundHttpPolicy::default()
    };

    let http = LaravelHttpBridge::with_policy(
        config.timeout_ms,
        config.connect_timeout_ms,
        &config.user_agent,
        policy,
    );

    let auth = match config.auth_token {
        Some(token) => AuthGuard::with_token(token),
        None => AuthGuard::disabled(),
    };

    let security_summary = json!({
        "block_private_networks": config.block_private_networks,
        "allowed_hosts_count": config.allowed_hosts.len(),
        "max_response_body_bytes": config.max_response_body_bytes,
        "max_connections": config.max_connections,
        "max_frame_bytes": MAX_LINE_BYTES,
    });

    let registry = Arc::new(
        ModuleRegistry::new(auth, security_summary)
            .register(LaravelHttpModule::new(http))
            .register(AsyncFanoutModule),
    );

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
