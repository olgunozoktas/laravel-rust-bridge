//! Long-lived Tokio sidecar server hosting out-of-process Rust modules for Laravel 13.
//!
//! Keeps one Tokio runtime and one `laravel::Application` HTTP connection pool alive across many
//! PHP requests or Horizon jobs. Speaks NDJSON (one JSON request per line, one JSON response per
//! line) over TCP (`tcp://127.0.0.1:7878` or `tcp://127.0.0.1:0`) or Unix domain sockets
//! (`unix:///path/to/socket.sock`).

mod protocol;

use std::env;
use std::io::{self, Write};
use std::path::PathBuf;
use std::process::ExitCode;
use std::sync::Arc;

use bridge_laravel_http::LaravelHttpBridge;
use protocol::{ModuleRegistry, RpcRequest, RpcResponse};
use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::net::TcpListener;
#[cfg(unix)]
use tokio::net::UnixListener;

/// Maximum NDJSON line length accepted from a client (4 MiB).
const MAX_LINE_BYTES: usize = 4 * 1024 * 1024;

#[derive(Debug)]
struct Config {
    listen: String,
    timeout_ms: u64,
    connect_timeout_ms: u64,
    user_agent: String,
}

impl Config {
    fn parse() -> Result<Self, String> {
        let mut config = Self {
            listen: "tcp://127.0.0.1:7878".to_owned(),
            timeout_ms: 30_000,
            connect_timeout_ms: 10_000,
            user_agent: format!("LaravelRustBridge/{}", env!("CARGO_PKG_VERSION")),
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
                "--help" | "-h" => {
                    println!(
                        "Usage: laravel-rust-bridge-sidecar [--listen tcp://127.0.0.1:7878 | unix:///path.sock] [--timeout-ms 30000] [--connect-timeout-ms 10000] [--user-agent NAME]"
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

    let http = LaravelHttpBridge::new(
        config.timeout_ms,
        config.connect_timeout_ms,
        &config.user_agent,
    );
    let registry = Arc::new(ModuleRegistry::new(http));

    let result = if let Some(addr) = config.listen.strip_prefix("tcp://") {
        serve_tcp(addr, registry).await
    } else if let Some(path) = config.listen.strip_prefix("unix://") {
        #[cfg(unix)]
        {
            serve_unix(PathBuf::from(path), registry).await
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
        serve_tcp(&config.listen, registry).await
    };

    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("sidecar error: {error}");
            ExitCode::FAILURE
        }
    }
}

async fn serve_tcp(addr: &str, registry: Arc<ModuleRegistry>) -> io::Result<()> {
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
                let registry = Arc::clone(&registry);
                tokio::spawn(async move {
                    let _ = handle_connection(stream, registry).await;
                });
            }
        }
    }

    Ok(())
}

#[cfg(unix)]
async fn serve_unix(path: PathBuf, registry: Arc<ModuleRegistry>) -> io::Result<()> {
    if path.exists() {
        return Err(io::Error::new(
            io::ErrorKind::AddrInUse,
            format!("socket path already exists: {}", path.display()),
        ));
    }

    let listener = UnixListener::bind(&path)?;
    println!("READY unix://{}", path.display());
    io::stdout().flush()?;

    loop {
        tokio::select! {
            _ = shutdown_signal() => {
                break;
            }
            accepted = listener.accept() => {
                let (stream, _peer) = accepted?;
                let registry = Arc::clone(&registry);
                tokio::spawn(async move {
                    let _ = handle_connection(stream, registry).await;
                });
            }
        }
    }

    Ok(())
}

async fn handle_connection<S>(stream: S, registry: Arc<ModuleRegistry>) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    let (read_half, mut write_half) = tokio::io::split(stream);
    let mut reader = BufReader::new(read_half);
    let mut line = String::new();

    loop {
        line.clear();
        let read = reader.read_line(&mut line).await?;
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
