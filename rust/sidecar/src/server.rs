//! Hardened Tokio NDJSON RPC server shared by the bundled sidecar and third-party sidecar binaries.

use std::io::{self, Write};
use std::net::SocketAddr;
#[cfg(unix)]
use std::path::PathBuf;
use std::sync::Arc;
use std::time::Duration;

use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::net::TcpListener;
#[cfg(unix)]
use tokio::net::UnixListener;
use tokio::sync::Semaphore;

use crate::protocol::{ModuleRegistry, RpcRequest, RpcResponse};

/// Maximum NDJSON line length accepted from a client (4 MiB).
pub const MAX_LINE_BYTES: usize = 4 * 1024 * 1024;

/// Initial read/write buffer capacity per persistent client connection (64 KiB).
const CONNECTION_BUFFER_BYTES: usize = 64 * 1024;

/// Shrink per-connection buffers back to `CONNECTION_BUFFER_BYTES` after oversized frames (> 256 KiB).
const MAX_RETAINED_BUFFER_BYTES: usize = 256 * 1024;

/// Maximum consecutive authentication failures tolerated before closing a client connection.
const MAX_AUTH_FAILURES_PER_CONNECTION: u8 = 3;

/// Runtime listener and resilience settings for [`serve_with_config`].
#[derive(Debug, Clone)]
pub struct ServerConfig {
    pub listen: String,
    pub allow_unauthenticated_network: bool,
    pub max_connections: usize,
    pub idle_timeout: Duration,
}

impl Default for ServerConfig {
    fn default() -> Self {
        Self {
            listen: "tcp://127.0.0.1:7878".to_owned(),
            allow_unauthenticated_network: false,
            max_connections: 256,
            idle_timeout: Duration::from_secs(60),
        }
    }
}

/// Starts listening on `config.listen` (`tcp://...` or `unix://...`) and dispatches NDJSON RPC
/// frames to the supplied [`ModuleRegistry`] until `SIGINT` or `SIGTERM`.
///
/// # Errors
///
/// Returns an [`io::Error`] if binding fails, TCP bind policy rejects an unauthenticated
/// non-loopback address, or the Unix socket path already exists.
pub async fn serve_with_config(
    config: &ServerConfig,
    registry: Arc<ModuleRegistry>,
) -> io::Result<()> {
    let permits = Arc::new(Semaphore::new(config.max_connections.max(1)));
    let idle_timeout = config.idle_timeout.max(Duration::from_secs(1));

    if let Some(addr) = config.listen.strip_prefix("tcp://") {
        validate_tcp_bind_policy(
            addr,
            registry.is_auth_enabled(),
            config.allow_unauthenticated_network,
        )?;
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
        validate_tcp_bind_policy(
            &config.listen,
            registry.is_auth_enabled(),
            config.allow_unauthenticated_network,
        )?;
        serve_tcp(&config.listen, registry, permits, idle_timeout).await
    }
}

/// Refuses binding a non-loopback TCP interface without authentication unless explicitly allowed.
///
/// # Errors
///
/// Returns [`io::ErrorKind::PermissionDenied`] when binding a non-loopback TCP address without auth.
pub fn validate_tcp_bind_policy(
    addr: &str,
    auth_enabled: bool,
    allow_unauthenticated_network: bool,
) -> io::Result<()> {
    if auth_enabled || allow_unauthenticated_network {
        return Ok(());
    }

    let is_loopback = if let Ok(sock) = addr.parse::<SocketAddr>() {
        sock.ip().is_loopback()
    } else {
        let host = addr
            .rsplit_once(':')
            .map_or(addr, |(h, _)| h)
            .trim_matches(['[', ']']);
        host.eq_ignore_ascii_case("localhost") || host == "127.0.0.1" || host == "::1"
    };

    if !is_loopback {
        return Err(io::Error::new(
            io::ErrorKind::PermissionDenied,
            format!(
                "refusing to bind non-loopback TCP address `{addr}` without `--auth-token-env` \
                 (pass `--allow-unauthenticated-network` only on an isolated private network)"
            ),
        ));
    }

    Ok(())
}

/// Binds a TCP listener and serves NDJSON RPC connections until shutdown signal.
///
/// # Errors
///
/// Returns an [`io::Error`] if TCP bind or accept fails.
pub async fn serve_tcp(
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
fn bind_private_unix_socket(path: &PathBuf) -> io::Result<UnixListener> {
    use std::os::unix::fs::PermissionsExt;

    // Set umask(0o177) around bind() so the Unix socket is created atomically with 0600 permissions,
    // closing the chmod race window between bind() and set_permissions().
    let previous_umask = unsafe { libc::umask(0o177) };
    let bind_result = UnixListener::bind(path);
    unsafe {
        libc::umask(previous_umask);
    }

    let listener = bind_result?;
    let _ = std::fs::set_permissions(path, std::fs::Permissions::from_mode(0o600));
    Ok(listener)
}

/// Binds an owner-only (`0600`) Unix domain socket and serves NDJSON RPC connections until shutdown.
///
/// # Errors
///
/// Returns an [`io::Error`] if the socket path already exists or binding fails.
#[cfg(unix)]
pub async fn serve_unix(
    path: PathBuf,
    registry: Arc<ModuleRegistry>,
    permits: Arc<Semaphore>,
    idle_timeout: Duration,
) -> io::Result<()> {
    if path.exists() {
        return Err(io::Error::new(
            io::ErrorKind::AddrInUse,
            format!("socket path already exists: {}", path.display()),
        ));
    }

    let listener = bind_private_unix_socket(&path)?;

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

    drop(listener);
    let _ = std::fs::remove_file(&path);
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
    let mut reader = BufReader::with_capacity(CONNECTION_BUFFER_BYTES, read_half);
    let mut line = String::with_capacity(4096);
    let mut write_buf = Vec::with_capacity(4096);
    let mut consecutive_auth_failures: u8 = 0;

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
            write_response(&mut write_half, &mut write_buf, &response).await?;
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

        let is_unauthorized = response
            .error
            .as_ref()
            .is_some_and(|err| err.code == "UNAUTHORIZED");

        write_response(&mut write_half, &mut write_buf, &response).await?;

        if is_unauthorized {
            consecutive_auth_failures = consecutive_auth_failures.saturating_add(1);
            if consecutive_auth_failures >= MAX_AUTH_FAILURES_PER_CONNECTION {
                break;
            }
        } else {
            consecutive_auth_failures = 0;
        }

        if line.capacity() > MAX_RETAINED_BUFFER_BYTES {
            line = String::with_capacity(CONNECTION_BUFFER_BYTES);
        }
        if write_buf.capacity() > MAX_RETAINED_BUFFER_BYTES {
            write_buf = Vec::with_capacity(CONNECTION_BUFFER_BYTES);
        }
    }

    Ok(())
}

async fn write_response<W>(
    writer: &mut W,
    write_buf: &mut Vec<u8>,
    response: &RpcResponse,
) -> io::Result<()>
where
    W: AsyncWrite + Unpin,
{
    write_buf.clear();
    serde_json::to_writer(&mut *write_buf, response)
        .map_err(|error| io::Error::new(io::ErrorKind::InvalidData, error))?;
    write_buf.push(b'\n');
    writer.write_all(write_buf).await?;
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

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn enforces_fail_closed_tcp_bind_policy() {
        assert!(validate_tcp_bind_policy("127.0.0.1:7878", false, false).is_ok());
        assert!(validate_tcp_bind_policy("[::1]:7878", false, false).is_ok());
        assert!(validate_tcp_bind_policy("localhost:7878", false, false).is_ok());
        assert!(validate_tcp_bind_policy("0.0.0.0:7878", false, false).is_err());
        assert!(validate_tcp_bind_policy("10.0.0.5:7878", false, false).is_err());
        assert!(validate_tcp_bind_policy("0.0.0.0:7878", true, false).is_ok());
        assert!(validate_tcp_bind_policy("0.0.0.0:7878", false, true).is_ok());
    }
}
