//! Long-lived Tokio sidecar server hosting out-of-process Rust modules for Laravel 13.
//!
//! Security and resilience features:
//! - Optional shared-secret authentication (`--auth-token-env <VAR>`) checked in constant time.
//! - Outbound SSRF policy (`--block-private-networks`, `--allowed-hosts`, `--max-response-bytes`).
//! - Strict bounded frame reading (`AsyncReadExt::take`) preventing unbounded line memory attacks.
//! - Active connection semaphore (`--max-connections`) and per-connection idle timeout.
//! - Owner-only (`0600`) Unix socket permissions when listening on `unix://`.

mod auth;
mod module;
mod modules;
mod protocol;

use std::env;
use std::io::{self, Write};
use std::path::PathBuf;
use std::process::ExitCode;
use std::sync::Arc;
use std::time::Duration;

use auth::AuthGuard;
use bridge_laravel_http::{DEFAULT_MAX_RESPONSE_BODY_BYTES, LaravelHttpBridge, OutboundHttpPolicy};
use modules::async_fanout::AsyncFanoutModule;
use modules::laravel_http::LaravelHttpModule;
use protocol::{ModuleRegistry, RpcRequest, RpcResponse};
use serde_json::json;
use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::net::TcpListener;
#[cfg(unix)]
use tokio::net::UnixListener;
use tokio::sync::Semaphore;

/// Maximum NDJSON line length accepted from a client (4 MiB).
const MAX_LINE_BYTES: usize = 4 * 1024 * 1024;

#[derive(Debug)]
struct Config {
    listen: String,
    timeout_ms: u64,
    connect_timeout_ms: u64,
    user_agent: String,
    auth_token: Option<String>,
    block_private_networks: bool,
    allowed_hosts: Vec<String>,
    max_response_body_bytes: usize,
    max_connections: usize,
    idle_timeout_ms: u64,
}

impl Config {
    fn parse() -> Result<Self, String> {
        let mut config = Self {
            listen: "tcp://127.0.0.1:7878".to_owned(),
            timeout_ms: 30_000,
            connect_timeout_ms: 10_000,
            user_agent: format!("LaravelRustBridge/{}", env!("CARGO_PKG_VERSION")),
            auth_token: None,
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
    let config = match Config::parse() {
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
    let permits = Arc::new(Semaphore::new(config.max_connections));
    let idle_timeout = Duration::from_millis(config.idle_timeout_ms.max(1_000));

    let result = if let Some(addr) = config.listen.strip_prefix("tcp://") {
        serve_tcp(addr, registry, permits, idle_timeout).await
    } else if let Some(path) = config.listen.strip_prefix("unix://") {
        #[cfg(unix)]
        {
            serve_unix(PathBuf::from(path), registry, permits, idle_timeout).await
        }
        #[cfg(not(unix))]
        {
            let _ = path;
            Err(io::Error::new(
                io::ErrorKind::Unsupported,
                "unix:// transport is only supported on Unix platforms",
            ))
        }
    } else {
        serve_tcp(&config.listen, registry, permits, idle_timeout).await
    };

    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("sidecar error: {error}");
            ExitCode::FAILURE
        }
    }
}

async fn serve_tcp(
    addr: &str,
    registry: Arc<ModuleRegistry>,
    permits: Arc<Semaphore>,
    idle_timeout: Duration,
) -> io::Result<()> {
    let listener = TcpListener::bind(addr).await?;
    let bound = listener.local_addr()?;

    println!("READY tcp://{bound}");
    io::stdout().flush()?;

    loop {
        tokio::select! {
            _ = shutdown_signal() => {
                break;
            }
            accepted = listener.accept() => {
                let (stream, _peer) = accepted?;
                let _ = stream.set_nodelay(true);
                let Ok(permit) = Arc::clone(&permits).try_acquire_owned() else {
                    drop(stream);
                    continue;
                };
                let registry = Arc::clone(&registry);
                tokio::spawn(async move {
                    let _permit = permit;
                    let _ = handle_connection(stream, registry, idle_timeout).await;
                });
            }
        }
    }

    Ok(())
}

#[cfg(unix)]
async fn serve_unix(
    path: PathBuf,
    registry: Arc<ModuleRegistry>,
    permits: Arc<Semaphore>,
    idle_timeout: Duration,
) -> io::Result<()> {
    use std::os::unix::fs::PermissionsExt;

    if path.exists() {
        return Err(io::Error::new(
            io::ErrorKind::AddrInUse,
            format!("socket path already exists: {}", path.display()),
        ));
    }

    let listener = UnixListener::bind(&path)?;
    // Restrict socket access to the owning user only (0600).
    let _ = std::fs::set_permissions(&path, std::fs::Permissions::from_mode(0o600));

    println!("READY unix://{}", path.display());
    io::stdout().flush()?;

    loop {
        tokio::select! {
            _ = shutdown_signal() => {
                break;
            }
            accepted = listener.accept() => {
                let (stream, _peer) = accepted?;
                let Ok(permit) = Arc::clone(&permits).try_acquire_owned() else {
                    drop(stream);
                    continue;
                };
                let registry = Arc::clone(&registry);
                tokio::spawn(async move {
                    let _permit = permit;
                    let _ = handle_connection(stream, registry, idle_timeout).await;
                });
            }
        }
    }

    Ok(())
}

async fn handle_connection<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    let (read_half, mut write_half) = tokio::io::split(stream);
    let mut reader = BufReader::new(read_half);
    let mut line = String::new();

    loop {
        line.clear();
        // Strictly cap frame allocation to MAX_LINE_BYTES + 1 before reading from the socket.
        let read_result = tokio::time::timeout(idle_timeout, async {
            let mut bounded = (&mut reader).take((MAX_LINE_BYTES + 1) as u64);
            bounded.read_line(&mut line).await
        })
        .await;

        let read = match read_result {
            Ok(Ok(bytes)) => bytes,
            Ok(Err(error)) => return Err(error),
            Err(_) => break,
        };

        if read == 0 {
            break;
        }

        if line.len() > MAX_LINE_BYTES {
            let response = RpcResponse::err(
                String::new(),
                "FRAME_TOO_LARGE",
                format!("request exceeds {MAX_LINE_BYTES} byte limit"),
            );
            write_response(&mut write_half, &response).await?;
            break;
        }

        let trimmed = line.trim();
        if trimmed.is_empty() {
            continue;
        }

        let response = match serde_json::from_str::<RpcRequest>(trimmed) {
            Ok(request) => registry.dispatch(request).await,
            Err(error) => RpcResponse::err(
                String::new(),
                "MALFORMED_JSON",
                format!("invalid JSON request: {error}"),
            ),
        };

        write_response(&mut write_half, &response).await?;
    }

    Ok(())
}

async fn write_response<W>(writer: &mut W, response: &RpcResponse) -> io::Result<()>
where
    W: AsyncWrite + Unpin,
{
    let mut encoded = serde_json::to_vec(response)
        .map_err(|error| io::Error::new(io::ErrorKind::InvalidData, error))?;
    encoded.push(b'\n');
    writer.write_all(&encoded).await?;
    writer.flush().await
}

async fn shutdown_signal() {
    let ctrl_c = async {
        let _ = tokio::signal::ctrl_c().await;
    };

    #[cfg(unix)]
    let terminate = async {
        if let Ok(mut signal) =
            tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
        {
            signal.recv().await;
        }
    };

    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();

    tokio::select! {
        () = ctrl_c => {}
        () = terminate => {}
    }
}
