//! Hardened Tokio NDJSON RPC server shared by the bundled sidecar and third-party sidecar binaries.

use std::io::{self, Write};
use std::net::SocketAddr;
#[cfg(unix)]
use std::path::PathBuf;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use tokio::net::TcpListener;
#[cfg(unix)]
use tokio::net::UnixListener;
use tokio::sync::Semaphore;

use crate::protocol::ModuleRegistry;

mod connection;

use connection::handle_connection_with_limit;
pub use connection::{
    MAX_ALLOWED_RESPONSE_BYTES, MIN_MAX_RESPONSE_BYTES, bounded_frame_remaining_capacity,
    effective_max_response_bytes, effective_write_timeout_ms, next_write_buf_capacity,
};
#[cfg(test)]
use connection::{MAX_CONSECUTIVE_BLANK_LINES, handle_connection};

/// Process-wide lock serializing `libc::umask(0o177)` around `UnixListener::bind`.
#[cfg(unix)]
static UMASK_LOCK: Mutex<()> = Mutex::new(());

/// Maximum NDJSON line length accepted from a client (4 MiB).
pub const MAX_LINE_BYTES: usize = 4 * 1024 * 1024;

/// Default maximum serialized NDJSON response frame length emitted by the server (16 MiB).
pub const DEFAULT_MAX_RESPONSE_BYTES: usize = 16 * 1024 * 1024;

/// Maximum permitted concurrent client connections (bounds `tokio::sync::Semaphore::new` cleanly).
pub const MAX_CONNECTIONS: usize = 65_535;

/// Pause after a failed `accept()` (for example `EMFILE`: too many open files) before the next try, so the
/// listener keeps running without a busy loop.
const ACCEPT_ERROR_BACKOFF: Duration = Duration::from_millis(100);

/// Maximum time waited on shutdown for in-flight RPC connections to finish before returning.
pub(super) const GRACEFUL_DRAIN_TIMEOUT: Duration = Duration::from_secs(5);

/// Maximum time waited while probing an existing Unix domain socket for a live listener.
#[cfg(unix)]
const SOCKET_PROBE_TIMEOUT: Duration = Duration::from_millis(250);

/// Guarantees the connection semaphore always has between `1` and `65_535` ([`MAX_CONNECTIONS`])
/// permits (formally verified by AnTT), preventing `tokio::sync::Semaphore::new()` panics.
///
/// @antt ensures: result >= 1 && result <= 65535
#[must_use]
pub const fn effective_max_connections(requested: usize) -> usize {
    if requested < 1 {
        1
    } else if requested > 65_535 {
        65_535
    } else {
        requested
    }
}

const _: () = assert!(MAX_CONNECTIONS == 65_535);

/// Runtime listener and resilience settings for [`serve_with_config`].
#[derive(Debug, Clone)]
pub struct ServerConfig {
    pub listen: String,
    pub allow_unauthenticated_network: bool,
    pub max_connections: usize,
    pub idle_timeout: Duration,
    pub max_response_bytes: usize,
}

impl Default for ServerConfig {
    fn default() -> Self {
        Self {
            listen: "tcp://127.0.0.1:7878".to_owned(),
            allow_unauthenticated_network: false,
            max_connections: 256,
            idle_timeout: Duration::from_secs(60),
            max_response_bytes: DEFAULT_MAX_RESPONSE_BYTES,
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
    let max_conns = effective_max_connections(config.max_connections);
    let permits = Arc::new(Semaphore::new(max_conns));
    let idle_timeout = config.idle_timeout.max(Duration::from_secs(1));
    let max_response_bytes = config.max_response_bytes;

    if let Some(addr) = config.listen.strip_prefix("tcp://") {
        validate_tcp_bind_policy(
            addr,
            registry.is_auth_enabled(),
            config.allow_unauthenticated_network,
        )?;
        warn_if_unauthenticated_tcp(registry.is_auth_enabled());
        serve_tcp_with_policy(
            addr,
            registry,
            permits,
            idle_timeout,
            config.allow_unauthenticated_network,
            max_response_bytes,
        )
        .await
    } else if let Some(path) = config.listen.strip_prefix("unix://") {
        let trimmed = path.trim();
        if trimmed.is_empty() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                "unix:// listen address requires a non-empty socket path",
            ));
        }
        #[cfg(unix)]
        {
            serve_unix_with_limit(
                PathBuf::from(trimmed),
                registry,
                permits,
                idle_timeout,
                max_response_bytes,
            )
            .await
        }
        #[cfg(not(unix))]
        {
            let _ = trimmed;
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
        serve_tcp_with_policy(
            &config.listen,
            registry,
            permits,
            idle_timeout,
            config.allow_unauthenticated_network,
            max_response_bytes,
        )
        .await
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

/// Verifies a resolved `SocketAddr` is loopback when authentication is disabled,
/// preventing `/etc/hosts` or DNS resolution of `localhost` from exposing an unauthenticated listener.
///
/// # Errors
///
/// Returns [`io::ErrorKind::PermissionDenied`] when the resolved address is non-loopback without auth.
pub fn validate_bound_tcp_addr(
    bound: SocketAddr,
    auth_enabled: bool,
    allow_unauthenticated_network: bool,
) -> io::Result<()> {
    if auth_enabled || allow_unauthenticated_network || bound.ip().is_loopback() {
        return Ok(());
    }

    Err(io::Error::new(
        io::ErrorKind::PermissionDenied,
        format!(
            "resolved TCP listener address `{bound}` is non-loopback without `--auth-token-env`"
        ),
    ))
}

/// Pre-resolves `addr` via `tokio::net::lookup_host` and validates EVERY candidate `SocketAddr`
/// BEFORE `TcpListener::bind()` is invoked, eliminating any post-bind exposure window.
async fn resolve_and_validate_tcp_addrs(
    addr: &str,
    auth_enabled: bool,
    allow_unauthenticated_network: bool,
) -> io::Result<Vec<SocketAddr>> {
    let resolved: Vec<SocketAddr> = tokio::net::lookup_host(addr).await?.collect();
    if resolved.is_empty() {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("TCP bind address `{addr}` resolved to zero addresses"),
        ));
    }
    for &sock in &resolved {
        validate_bound_tcp_addr(sock, auth_enabled, allow_unauthenticated_network)?;
    }
    Ok(resolved)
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
    serve_tcp_with_policy(
        addr,
        registry,
        permits,
        idle_timeout,
        false,
        DEFAULT_MAX_RESPONSE_BYTES,
    )
    .await
}

async fn serve_tcp_with_policy(
    addr: &str,
    registry: Arc<ModuleRegistry>,
    permits: Arc<Semaphore>,
    idle_timeout: Duration,
    allow_unauthenticated_network: bool,
    max_response_bytes: usize,
) -> io::Result<()> {
    let max_permits = u32::try_from(permits.available_permits()).unwrap_or(u32::MAX);
    let resolved = resolve_and_validate_tcp_addrs(
        addr,
        registry.is_auth_enabled(),
        allow_unauthenticated_network,
    )
    .await?;
    let listener = TcpListener::bind(&resolved[..]).await?;
    let bound = listener.local_addr()?;
    validate_bound_tcp_addr(
        bound,
        registry.is_auth_enabled(),
        allow_unauthenticated_network,
    )?;

    println!("READY tcp://{bound}");
    io::stdout().flush()?;

    // One signal listener for the whole accept loop: a new listener on each loop pass costs a registration on every
    // accept, and a signal that arrives between two passes is lost.
    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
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
                let conn_shutdown = shutdown_rx.clone();
                tokio::spawn(async move {
                    let _permit = permit;
                    let _ = handle_connection_with_limit(
                        stream,
                        registry,
                        idle_timeout,
                        conn_shutdown,
                        max_response_bytes,
                    )
                    .await;
                });
            }
        }
    }

    let drain_deadline = tokio::time::Instant::now() + GRACEFUL_DRAIN_TIMEOUT;
    let _ = shutdown_tx.send(Some(drain_deadline));
    drop(listener);
    drain_active_connections(&permits, max_permits, drain_deadline).await;

    Ok(())
}

async fn drain_active_connections(
    permits: &Semaphore,
    max_permits: u32,
    drain_deadline: tokio::time::Instant,
) {
    if max_permits == 0 {
        return;
    }
    let _ = tokio::time::timeout_at(drain_deadline, permits.acquire_many(max_permits)).await;
}

#[cfg(unix)]
fn socket_lock_path(path: &std::path::Path) -> PathBuf {
    let mut os = path.as_os_str().to_os_string();
    os.push(".lock");
    PathBuf::from(os)
}

/// Advisory `flock(LOCK_EX | LOCK_NB)` RAII guard on a sibling `<socket>.lock` file serializing
/// stale-socket probing, unlinking, and binding across concurrent restarts.
#[cfg(unix)]
struct UnixSocketBindLock {
    _file: std::fs::File,
}

#[cfg(unix)]
impl UnixSocketBindLock {
    fn acquire(socket_path: &std::path::Path) -> io::Result<Self> {
        use std::os::unix::fs::{MetadataExt, OpenOptionsExt};
        use std::os::unix::io::AsRawFd;

        let lock_path = socket_lock_path(socket_path);
        let file = std::fs::OpenOptions::new()
            .create(true)
            .read(true)
            .write(true)
            .mode(0o600)
            .custom_flags(libc::O_NOFOLLOW | libc::O_CLOEXEC)
            .open(&lock_path)?;

        let meta = file.metadata()?;
        if !meta.file_type().is_file() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                format!(
                    "socket bind lock path is not a regular file: {}",
                    lock_path.display()
                ),
            ));
        }

        let euid = unsafe { libc::geteuid() };
        if meta.uid() != euid {
            return Err(io::Error::new(
                io::ErrorKind::PermissionDenied,
                format!(
                    "socket bind lock file is not owned by effective uid {euid}: {}",
                    lock_path.display()
                ),
            ));
        }

        // Enforce owner-only 0600 permissions directly on the open file descriptor (zero path TOCTOU).
        let fchmod_rc = unsafe { libc::fchmod(file.as_raw_fd(), 0o600) };
        if fchmod_rc != 0 {
            return Err(io::Error::last_os_error());
        }

        loop {
            let rc = unsafe { libc::flock(file.as_raw_fd(), libc::LOCK_EX | libc::LOCK_NB) };
            if rc == 0 {
                return Ok(Self { _file: file });
            }
            let err = io::Error::last_os_error();
            if err.kind() == io::ErrorKind::Interrupted {
                continue;
            }
            if err.kind() == io::ErrorKind::WouldBlock {
                return Err(io::Error::new(
                    io::ErrorKind::AddrInUse,
                    format!(
                        "another process holds the socket bind lock: {}",
                        lock_path.display()
                    ),
                ));
            }
            return Err(err);
        }
    }
}

#[cfg(unix)]
fn bind_private_unix_socket(path: &PathBuf) -> io::Result<(UnixListener, SocketFileGuard)> {
    use std::os::unix::fs::{FileTypeExt, MetadataExt};

    // Hold UMASK_LOCK while setting umask(0o177) around bind() so the Unix socket is created
    // atomically with 0600 permissions without racing other threads in the Tokio runtime.
    let _guard = UMASK_LOCK
        .lock()
        .unwrap_or_else(std::sync::PoisonError::into_inner);
    let previous_umask = unsafe { libc::umask(0o177) };
    let bind_result = UnixListener::bind(path);
    unsafe {
        libc::umask(previous_umask);
    }
    drop(_guard);

    let listener = bind_result?;
    let meta = std::fs::symlink_metadata(path)?;
    if !meta.file_type().is_socket() {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("bound path is not a Unix domain socket: {}", path.display()),
        ));
    }
    // Fail closed if the bound socket is not owned by our effective UID or did not receive 0600
    // under umask(0o177), avoiding any path-based chmod(2) symlink TOCTOU window. The caller already
    // holds `UnixSocketBindLock` here, so clean up directly on validation error without re-locking.
    let dev = meta.dev();
    let ino = meta.ino();
    let euid = unsafe { libc::geteuid() };
    if meta.uid() != euid {
        if let Ok(latest) = std::fs::symlink_metadata(path)
            && latest.dev() == dev
            && latest.ino() == ino
        {
            let _ = std::fs::remove_file(path);
        }
        return Err(io::Error::new(
            io::ErrorKind::PermissionDenied,
            format!(
                "bound Unix socket is not owned by effective uid {euid}: {}",
                path.display()
            ),
        ));
    }
    if (meta.mode() & 0o777) != 0o600 {
        if let Ok(latest) = std::fs::symlink_metadata(path)
            && latest.dev() == dev
            && latest.ino() == ino
        {
            let _ = std::fs::remove_file(path);
        }
        return Err(io::Error::new(
            io::ErrorKind::PermissionDenied,
            format!(
                "bound Unix socket `{}` has unexpected mode {:04o} (expected 0600 under umask 0177)",
                path.display(),
                meta.mode() & 0o777
            ),
        ));
    }

    let guard = SocketFileGuard {
        path: path.clone(),
        dev,
        ino,
    };

    Ok((listener, guard))
}

/// Removes the sidecar's Unix socket file when the server stops, on every exit path (RAII guard),
/// acquiring the sibling `<socket>.lock` advisory flock before verifying `(st_dev, st_ino)` and
/// unlinking so a restarting server cannot have its new live socket removed in a `stat` -> `unlink` race.
#[cfg(unix)]
struct SocketFileGuard {
    path: PathBuf,
    dev: u64,
    ino: u64,
}

#[cfg(unix)]
impl SocketFileGuard {
    #[cfg(test)]
    fn new(path: PathBuf) -> io::Result<Self> {
        use std::os::unix::fs::MetadataExt;
        let meta = std::fs::symlink_metadata(&path)?;
        Ok(Self {
            path,
            dev: meta.dev(),
            ino: meta.ino(),
        })
    }
}

#[cfg(unix)]
impl Drop for SocketFileGuard {
    fn drop(&mut self) {
        use std::os::unix::fs::MetadataExt;
        let Ok(_bind_lock) = UnixSocketBindLock::acquire(&self.path) else {
            return;
        };
        if let Ok(meta) = std::fs::symlink_metadata(&self.path)
            && meta.dev() == self.dev
            && meta.ino() == self.ino
        {
            let _ = std::fs::remove_file(&self.path);
        }
    }
}

/// Makes `path` free for a new listener. A socket file that no process listens on (left by a crash or
/// `SIGKILL`) is verified to be owned by our effective UID, probed asynchronously with a short timeout,
/// and removed only after re-verifying its owner UID and `(st_dev, st_ino)` under the sibling
/// `<socket>.lock` advisory lock.
#[cfg(unix)]
async fn clear_stale_socket(path: &std::path::Path) -> io::Result<()> {
    clear_stale_socket_for_uid(path, unsafe { libc::geteuid() }).await
}

#[cfg(unix)]
async fn clear_stale_socket_for_uid(path: &std::path::Path, expected_uid: u32) -> io::Result<()> {
    use std::os::unix::fs::{FileTypeExt, MetadataExt};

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
    if metadata.uid() != expected_uid {
        return Err(io::Error::new(
            io::ErrorKind::PermissionDenied,
            format!(
                "stale Unix socket is not owned by effective uid {expected_uid}: {}",
                path.display()
            ),
        ));
    }
    let orig_dev = metadata.dev();
    let orig_ino = metadata.ino();

    match tokio::time::timeout(SOCKET_PROBE_TIMEOUT, tokio::net::UnixStream::connect(path)).await {
        Ok(Ok(_)) | Err(_) => Err(io::Error::new(
            io::ErrorKind::AddrInUse,
            format!("another process listens on socket: {}", path.display()),
        )),
        Ok(Err(error)) if error.kind() == io::ErrorKind::ConnectionRefused => {
            // Re-verify the exact socket owner UID and inode before unlinking so a concurrent
            // restart's fresh socket or another user's socket is never deleted.
            let latest = match std::fs::symlink_metadata(path) {
                Ok(latest) => latest,
                Err(err) if err.kind() == io::ErrorKind::NotFound => return Ok(()),
                Err(err) => return Err(err),
            };
            if latest.uid() != expected_uid {
                return Err(io::Error::new(
                    io::ErrorKind::PermissionDenied,
                    format!(
                        "Unix socket owner changed concurrently during stale cleanup (expected uid {expected_uid}): {}",
                        path.display()
                    ),
                ));
            }
            if !latest.file_type().is_socket()
                || latest.dev() != orig_dev
                || latest.ino() != orig_ino
            {
                return Err(io::Error::new(
                    io::ErrorKind::AddrInUse,
                    format!(
                        "socket path changed concurrently during stale cleanup: {}",
                        path.display()
                    ),
                ));
            }
            match std::fs::remove_file(path) {
                Ok(()) => Ok(()),
                Err(err) if err.kind() == io::ErrorKind::NotFound => Ok(()),
                Err(err) => Err(err),
            }
        }
        Ok(Err(error)) if error.kind() == io::ErrorKind::NotFound => Ok(()),
        Ok(Err(error)) => Err(error),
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
    serve_unix_with_limit(
        path,
        registry,
        permits,
        idle_timeout,
        DEFAULT_MAX_RESPONSE_BYTES,
    )
    .await
}

#[cfg(unix)]
async fn serve_unix_with_limit(
    path: PathBuf,
    registry: Arc<ModuleRegistry>,
    permits: Arc<Semaphore>,
    idle_timeout: Duration,
    max_response_bytes: usize,
) -> io::Result<()> {
    if path.as_os_str().is_empty() || path.to_str().is_some_and(|s| s.trim().is_empty()) {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            "unix:// listen address requires a non-empty socket path",
        ));
    }
    let max_permits = u32::try_from(permits.available_permits()).unwrap_or(u32::MAX);
    let (listener, _socket_file) = {
        let _bind_lock = UnixSocketBindLock::acquire(&path)?;
        clear_stale_socket(&path).await?;
        bind_private_unix_socket(&path)?
    };

    println!("READY unix://{}", path.display());
    io::stdout().flush()?;

    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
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
                let conn_shutdown = shutdown_rx.clone();
                tokio::spawn(async move {
                    let _permit = permit;
                    let _ = handle_connection_with_limit(
                        stream,
                        registry,
                        idle_timeout,
                        conn_shutdown,
                        max_response_bytes,
                    )
                    .await;
                });
            }
        }
    }

    let drain_deadline = tokio::time::Instant::now() + GRACEFUL_DRAIN_TIMEOUT;
    let _ = shutdown_tx.send(Some(drain_deadline));
    drop(listener);
    drain_active_connections(&permits, max_permits, drain_deadline).await;
    Ok(())
}

async fn shutdown_signal() {
    let ctrl_c = async {
        if let Err(error) = tokio::signal::ctrl_c().await {
            eprintln!("WARNING: failed to register SIGINT handler: {error}");
            std::future::pending::<()>().await;
        }
    };

    #[cfg(unix)]
    let terminate = async {
        match tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()) {
            Ok(mut signal) => {
                signal.recv().await;
            }
            Err(error) => {
                eprintln!("WARNING: failed to register SIGTERM handler: {error}");
                std::future::pending::<()>().await;
            }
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
mod hold_tests;
#[cfg(test)]
mod tests;
