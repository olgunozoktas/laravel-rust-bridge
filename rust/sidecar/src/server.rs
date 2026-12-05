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

/// Maximum consecutive blank lines tolerated before closing a client connection, so blank lines cannot keep an
/// unauthenticated connection (and its connection slot) open by restarting the idle timer forever.
const MAX_CONSECUTIVE_BLANK_LINES: u8 = 16;

/// Pause after a failed `accept()` (for example `EMFILE`: too many open files) before the next try, so the
/// listener keeps running without a busy loop.
const ACCEPT_ERROR_BACKOFF: Duration = Duration::from_millis(100);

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
        warn_if_unauthenticated_tcp(registry.is_auth_enabled());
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
        warn_if_unauthenticated_tcp(registry.is_auth_enabled());
        serve_tcp(&config.listen, registry, permits, idle_timeout).await
    }
}

/// Any local process (or a web page that makes the browser post to loopback) can reach a TCP listener, so a
/// TCP sidecar without a token is a risk even on loopback. `unix://` (owner-only `0600`) or a token closes it.
fn warn_if_unauthenticated_tcp(auth_enabled: bool) {
    if !auth_enabled {
        eprintln!(
            "WARNING: TCP listener without an auth token: any local process can call this sidecar. \
             Use unix:// or set --auth-token-env."
        );
    }
}

/// Handles a failed `accept()`: writes the reason to stderr and waits [`ACCEPT_ERROR_BACKOFF`]. The listener keeps
/// running: one failure (for example `EMFILE` under load) must not stop the whole daemon.
async fn accept_error_backoff(error: &io::Error) {
    eprintln!(
        "accept failed: {error}; retrying in {} ms",
        ACCEPT_ERROR_BACKOFF.as_millis()
    );
    tokio::time::sleep(ACCEPT_ERROR_BACKOFF).await;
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

    // One signal listener for the whole accept loop: a new listener on each loop pass costs a registration on every
    // accept, and a signal that arrives between two passes is lost.
    let shutdown = shutdown_signal();
    tokio::pin!(shutdown);

    loop {
        tokio::select! {
            () = &mut shutdown => {
                break;
            }
            accepted = listener.accept() => {
                let (stream, _peer) = match accepted {
                    Ok(pair) => pair,
                    Err(error) => {
                        accept_error_backoff(&error).await;
                        continue;
                    }
                };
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

/// Removes the sidecar's Unix socket file when the server stops, on every exit path (RAII guard).
#[cfg(unix)]
struct SocketFileGuard(PathBuf);

#[cfg(unix)]
impl Drop for SocketFileGuard {
    fn drop(&mut self) {
        let _ = std::fs::remove_file(&self.0);
    }
}

/// Makes `path` free for a new listener. A socket file that no process listens on (left by a crash or
/// `SIGKILL`) is stale and is removed. A live listener, or a path that is not a socket, is refused.
#[cfg(unix)]
fn clear_stale_socket(path: &std::path::Path) -> io::Result<()> {
    use std::os::unix::fs::FileTypeExt;

    let metadata = match std::fs::symlink_metadata(path) {
        Ok(metadata) => metadata,
        Err(error) if error.kind() == io::ErrorKind::NotFound => return Ok(()),
        Err(error) => return Err(error),
    };
    if !metadata.file_type().is_socket() {
        return Err(io::Error::new(
            io::ErrorKind::AlreadyExists,
            format!("path exists and is not a socket: {}", path.display()),
        ));
    }
    match std::os::unix::net::UnixStream::connect(path) {
        Ok(_) => Err(io::Error::new(
            io::ErrorKind::AddrInUse,
            format!("another process listens on socket: {}", path.display()),
        )),
        Err(error) if error.kind() == io::ErrorKind::ConnectionRefused => {
            std::fs::remove_file(path)
        }
        Err(error) => Err(error),
    }
}

/// Binds an owner-only (`0600`) Unix domain socket and serves NDJSON RPC connections until shutdown.
///
/// A stale socket file from a crashed run is removed first; the socket file is removed again when the
/// server stops.
///
/// # Errors
///
/// Returns an [`io::Error`] if another process listens on the path, the path is not a socket, or binding fails.
#[cfg(unix)]
pub async fn serve_unix(
    path: PathBuf,
    registry: Arc<ModuleRegistry>,
    permits: Arc<Semaphore>,
    idle_timeout: Duration,
) -> io::Result<()> {
    clear_stale_socket(&path)?;
    let listener = bind_private_unix_socket(&path)?;
    let _socket_file = SocketFileGuard(path.clone());

    println!("READY unix://{}", path.display());
    io::stdout().flush()?;

    let shutdown = shutdown_signal();
    tokio::pin!(shutdown);

    loop {
        tokio::select! {
            () = &mut shutdown => {
                break;
            }
            accepted = listener.accept() => {
                let (stream, _peer) = match accepted {
                    Ok(pair) => pair,
                    Err(error) => {
                        accept_error_backoff(&error).await;
                        continue;
                    }
                };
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
    // A connection runs its requests one after another (read a line, then write its answer), so one `BufReader` owns
    // the whole stream and writes pass through it. `tokio::io::split` would add a lock to each read and each write.
    let mut reader = BufReader::with_capacity(CONNECTION_BUFFER_BYTES, stream);
    let mut line = String::with_capacity(4096);
    let mut write_buf = Vec::with_capacity(4096);
    let mut consecutive_auth_failures: u8 = 0;
    let mut consecutive_blank_lines: u8 = 0;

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
            write_response(reader.get_mut(), &mut write_buf, &response).await?;
            break;
        }

        let trimmed = line.trim();
        if trimmed.is_empty() {
            consecutive_blank_lines = consecutive_blank_lines.saturating_add(1);
            if consecutive_blank_lines >= MAX_CONSECUTIVE_BLANK_LINES {
                break;
            }
            continue;
        }
        consecutive_blank_lines = 0;

        let request = match serde_json::from_str::<RpcRequest>(trimmed) {
            Ok(request) => request,
            Err(error) => {
                // A peer that does not speak NDJSON RPC (for example an HTTP request sent to this port) gets one
                // error and then the connection ends, so no later line of its input runs as an RPC frame.
                let response = RpcResponse::err(
                    String::new(),
                    "MALFORMED_JSON",
                    format!("invalid JSON request: {error}"),
                );
                write_response(reader.get_mut(), &mut write_buf, &response).await?;
                break;
            }
        };
        let response = registry.dispatch(request).await;

        let is_unauthorized = response
            .error
            .as_ref()
            .is_some_and(|err| err.code == "UNAUTHORIZED");

        write_response(reader.get_mut(), &mut write_buf, &response).await?;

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

    use crate::auth::AuthGuard;

    /// Writes `input` to a fresh connection, closes the write side, and returns every response line.
    async fn exchange(auth: AuthGuard, input: &str) -> Vec<String> {
        let registry = Arc::new(ModuleRegistry::new(auth, serde_json::json!({})));
        let (mut client, server) = tokio::io::duplex(64 * 1024);
        let task = tokio::spawn(handle_connection(server, registry, Duration::from_secs(2)));
        client.write_all(input.as_bytes()).await.unwrap();
        client.shutdown().await.unwrap();
        let mut text = String::new();
        client.read_to_string(&mut text).await.unwrap();
        task.await.unwrap().unwrap();
        text.lines().map(str::to_owned).collect()
    }

    const HEALTH: &str = "{\"id\":\"x\",\"module\":\"system\",\"action\":\"health\"}\n";

    #[tokio::test]
    async fn hardening_http_request_gets_one_error_and_its_body_never_runs() {
        let request = format!(
            "POST / HTTP/1.1\r\nHost: 127.0.0.1:7878\r\nContent-Type: text/plain\r\nContent-Length: {}\r\n\r\n{HEALTH}",
            HEALTH.len()
        );
        let lines = exchange(AuthGuard::disabled(), &request).await;
        assert_eq!(lines.len(), 1, "expected one reply, got {lines:?}");
        assert!(lines[0].contains("MALFORMED_JSON"));
        assert!(!lines.iter().any(|line| line.contains("\"ok\":true")));
    }

    #[tokio::test]
    async fn hardening_valid_frames_still_run_on_one_connection() {
        let lines = exchange(AuthGuard::disabled(), &format!("{HEALTH}\n{HEALTH}")).await;
        assert_eq!(lines.len(), 2, "got {lines:?}");
        assert!(
            lines
                .iter()
                .all(|line| line.contains("\"id\":\"x\"") && line.contains("\"ok\":true"))
        );
    }

    #[tokio::test]
    async fn hardening_blank_lines_close_the_connection() {
        let registry = Arc::new(ModuleRegistry::new(
            AuthGuard::disabled(),
            serde_json::json!({}),
        ));
        let (mut client, server) = tokio::io::duplex(64 * 1024);
        let task = tokio::spawn(handle_connection(server, registry, Duration::from_secs(30)));
        // The write side stays open: only the blank-line limit can end the connection before the 30 s idle timeout.
        client
            .write_all(
                "\n".repeat(usize::from(MAX_CONSECUTIVE_BLANK_LINES))
                    .as_bytes(),
            )
            .await
            .unwrap();
        let ended = tokio::time::timeout(Duration::from_secs(2), task).await;
        assert!(
            ended.is_ok(),
            "the connection stayed open after {MAX_CONSECUTIVE_BLANK_LINES} blank lines"
        );
        let mut text = String::new();
        client.read_to_string(&mut text).await.unwrap();
        assert!(text.is_empty());
    }

    #[cfg(unix)]
    fn socket_dir(name: &str) -> PathBuf {
        // A short, relative path (cargo runs tests in the package folder): a Unix socket path must be shorter
        // than SUN_LEN (104 bytes on macOS), also inside a deep copy of the repository.
        let dir = PathBuf::from("../../target/sts").join(name);
        std::fs::create_dir_all(&dir).unwrap();
        let _ = std::fs::remove_file(dir.join("s.sock"));
        dir
    }

    #[cfg(unix)]
    #[test]
    fn hardening_stale_socket_file_is_removed() {
        let path = socket_dir("stale").join("s.sock");
        drop(std::os::unix::net::UnixListener::bind(&path).unwrap());
        assert!(
            path.exists(),
            "a dropped std listener leaves its socket file"
        );
        clear_stale_socket(&path).unwrap();
        assert!(!path.exists());
    }

    #[cfg(unix)]
    #[test]
    fn hardening_live_socket_is_refused() {
        let path = socket_dir("live").join("s.sock");
        let listener = std::os::unix::net::UnixListener::bind(&path).unwrap();
        let error = clear_stale_socket(&path).unwrap_err();
        assert_eq!(error.kind(), io::ErrorKind::AddrInUse);
        assert!(path.exists());
        drop(listener);
        let _ = std::fs::remove_file(&path);
    }

    #[cfg(unix)]
    #[test]
    fn hardening_regular_file_is_refused() {
        let path = socket_dir("file").join("s.sock");
        std::fs::write(&path, b"not a socket").unwrap();
        let error = clear_stale_socket(&path).unwrap_err();
        assert_eq!(error.kind(), io::ErrorKind::AlreadyExists);
        assert!(path.exists());
        let _ = std::fs::remove_file(&path);
    }

    #[cfg(unix)]
    #[test]
    fn hardening_socket_file_guard_removes_the_file() {
        let path = socket_dir("guard").join("s.sock");
        let listener = std::os::unix::net::UnixListener::bind(&path).unwrap();
        drop(SocketFileGuard(path.clone()));
        assert!(!path.exists());
        drop(listener);
    }
}
