//! One client connection of the sidecar server: bounded NDJSON frames, idle timeout, pre-auth deadline,
//! watch-based graceful shutdown drain, dispatch, and the limits that close a connection
//! (oversized frame, malformed JSON, repeated auth failures, blank lines).

use std::io;
use std::sync::Arc;
use std::time::Duration;

use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::sync::watch;

#[cfg(test)]
use super::DEFAULT_MAX_RESPONSE_BYTES;
use super::{GRACEFUL_DRAIN_TIMEOUT, MAX_LINE_BYTES};
use crate::protocol::{ModuleRegistry, RpcResponse};

/// Initial read/write buffer capacity per persistent client connection (64 KiB).
const CONNECTION_BUFFER_BYTES: usize = 64 * 1024;

/// Shrink per-connection buffers back to `CONNECTION_BUFFER_BYTES` after oversized frames (> 256 KiB).
const MAX_RETAINED_BUFFER_BYTES: usize = 256 * 1024;

/// Maximum consecutive authentication failures tolerated before closing a client connection.
const MAX_AUTH_FAILURES_PER_CONNECTION: u8 = 3;

/// Maximum consecutive blank lines tolerated before closing a client connection, so blank lines cannot keep an
/// unauthenticated connection (and its connection slot) open by restarting the idle timer forever.
pub(super) const MAX_CONSECUTIVE_BLANK_LINES: u8 = 16;

/// Short hard deadline for an unauthenticated connection to complete its first valid authenticated RPC.
pub(super) const PRE_AUTH_TIMEOUT: Duration = Duration::from_secs(5);

/// Minimum allowed maximum serialized NDJSON response frame size (512 bytes), ensuring error
/// fallback frames always fit inside the wire budget.
pub const MIN_MAX_RESPONSE_BYTES: usize = 512;

/// Floors `max_response_bytes` to at least [`MIN_MAX_RESPONSE_BYTES`] (`512`, formally verified by AnTT).
///
/// @antt ensures: result >= 512 && result >= requested
#[must_use]
pub const fn effective_max_response_bytes(requested: usize) -> usize {
    if requested < 512 { 512 } else { requested }
}

const _: () = assert!(MIN_MAX_RESPONSE_BYTES == 512);

/// Clamps a connection's write timeout against remaining pre-auth or shutdown-drain budget
/// (formally verified by AnTT).
///
/// @antt requires: idle_ms >= 1 && cap_ms >= 1
/// @antt ensures: result >= 1 && result <= idle_ms && result <= cap_ms
#[must_use]
pub const fn effective_write_timeout_ms(idle_ms: u64, cap_ms: u64) -> u64 {
    if cap_ms < idle_ms { cap_ms } else { idle_ms }
}

fn compute_write_timeout(
    idle_timeout: Duration,
    authenticated: bool,
    pre_auth_deadline: tokio::time::Instant,
    drain_deadline: Option<tokio::time::Instant>,
) -> Option<Duration> {
    let now = tokio::time::Instant::now();
    let idle_ms = u64::try_from(idle_timeout.as_millis())
        .unwrap_or(u64::MAX)
        .max(1);
    let mut cap_ms = idle_ms;
    let mut exact_cap = idle_timeout;

    if !authenticated {
        let rem = pre_auth_deadline.saturating_duration_since(now);
        if rem.is_zero() {
            return None;
        }
        let rem_ms = u64::try_from(rem.as_millis()).unwrap_or(u64::MAX).max(1);
        cap_ms = effective_write_timeout_ms(cap_ms, rem_ms);
        exact_cap = exact_cap.min(rem);
    }

    if let Some(deadline) = drain_deadline {
        let rem = deadline.saturating_duration_since(now);
        if rem.is_zero() {
            return None;
        }
        let rem_ms = u64::try_from(rem.as_millis()).unwrap_or(u64::MAX).max(1);
        cap_ms = effective_write_timeout_ms(cap_ms, rem_ms);
        exact_cap = exact_cap.min(rem);
    }

    Some(Duration::from_millis(cap_ms).min(exact_cap))
}

/// Synchronizes a connection's local `drain_deadline` with the server's broadcast shutdown deadline,
/// treating a dropped `watch::Sender` identically to shutdown so a connection never busy-spins.
fn sync_shutdown_deadline(
    shutdown: &watch::Receiver<Option<tokio::time::Instant>>,
    shutdown_closed: &mut bool,
    drain_deadline: &mut Option<tokio::time::Instant>,
) -> Option<tokio::time::Instant> {
    if let Some(global_deadline) = *shutdown.borrow() {
        *drain_deadline = Some(global_deadline);
    } else if shutdown.has_changed().is_err() {
        *shutdown_closed = true;
    }

    if *shutdown_closed && drain_deadline.is_none() {
        *drain_deadline = Some(tokio::time::Instant::now() + GRACEFUL_DRAIN_TIMEOUT);
    }

    *drain_deadline
}

#[cfg(test)]
pub(super) async fn handle_connection<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
    shutdown: watch::Receiver<Option<tokio::time::Instant>>,
) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    handle_connection_with_limit(
        stream,
        registry,
        idle_timeout,
        shutdown,
        DEFAULT_MAX_RESPONSE_BYTES,
    )
    .await
}

pub(super) async fn handle_connection_with_limit<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
    mut shutdown: watch::Receiver<Option<tokio::time::Instant>>,
    max_response_bytes: usize,
) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    // A connection runs its requests one after another (read a line, then write its answer), so one `BufReader` owns
    // the whole stream and writes pass through it. `tokio::io::split` would add a lock to each read and each write.
    let mut reader = BufReader::with_capacity(CONNECTION_BUFFER_BYTES, stream);
    let mut line = String::with_capacity(4096);
    let mut write_buf = Vec::with_capacity(4096);
    let mut pending_holds = Vec::new();
    let mut consecutive_auth_failures: u8 = 0;
    let mut consecutive_blank_lines: u8 = 0;
    let mut authenticated = !registry.is_auth_enabled();
    let pre_auth_deadline = tokio::time::Instant::now() + PRE_AUTH_TIMEOUT.min(idle_timeout);
    let mut drain_deadline: Option<tokio::time::Instant> = None;
    let mut shutdown_closed = false;
    let max_response_bytes = effective_max_response_bytes(max_response_bytes);

    loop {
        if let Some(dl) =
            sync_shutdown_deadline(&shutdown, &mut shutdown_closed, &mut drain_deadline)
        {
            // Only finish already-complete buffered frames on shutdown; abort idle sockets and incomplete partial lines.
            if !reader.buffer().contains(&b'\n') {
                if let Some(wt) =
                    compute_write_timeout(idle_timeout, authenticated, pre_auth_deadline, Some(dl))
                {
                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                }
                pending_holds.clear();
                break;
            }
        }

        let mut read_timeout = if authenticated {
            idle_timeout
        } else {
            let remaining =
                pre_auth_deadline.saturating_duration_since(tokio::time::Instant::now());
            if remaining.is_zero() {
                pending_holds.clear();
                break;
            }
            remaining
        };
        if let Some(dl) = drain_deadline {
            let rem = dl.saturating_duration_since(tokio::time::Instant::now());
            if rem.is_zero() {
                pending_holds.clear();
                break;
            }
            read_timeout = read_timeout.min(rem);
        }

        // Strictly cap frame allocation to MAX_LINE_BYTES + 1 before reading from the socket.
        let max_remaining = (MAX_LINE_BYTES + 1).saturating_sub(line.len()) as u64;
        let read_result = if drain_deadline.is_some() {
            tokio::time::timeout(read_timeout, async {
                let mut bounded = (&mut reader).take(max_remaining);
                bounded.read_line(&mut line).await
            })
            .await
        } else {
            tokio::select! {
                biased;
                changed = shutdown.changed() => {
                    if changed.is_err() {
                        // Treat dropped watch::Sender identically to shutdown so we never spin at 100% CPU.
                        shutdown_closed = true;
                    }
                    if let Some(dl) = sync_shutdown_deadline(
                        &shutdown,
                        &mut shutdown_closed,
                        &mut drain_deadline,
                    ) {
                        // Abort idle connections and incomplete partial lines immediately on shutdown.
                        if !reader.buffer().contains(&b'\n') {
                            if let Some(wt) = compute_write_timeout(
                                idle_timeout,
                                authenticated,
                                pre_auth_deadline,
                                Some(dl),
                            ) {
                                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                            }
                            pending_holds.clear();
                            break;
                        }
                    }
                    continue;
                }
                res = tokio::time::timeout(read_timeout, async {
                    let mut bounded = (&mut reader).take(max_remaining);
                    bounded.read_line(&mut line).await
                }) => res,
            }
        };

        let read = match read_result {
            Ok(Ok(bytes)) => bytes,
            Ok(Err(error)) => {
                if let Some(wt) = compute_write_timeout(
                    idle_timeout,
                    authenticated,
                    pre_auth_deadline,
                    drain_deadline,
                ) {
                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                }
                pending_holds.clear();
                return Err(error);
            }
            Err(_) => {
                if let Some(wt) = compute_write_timeout(
                    idle_timeout,
                    authenticated,
                    pre_auth_deadline,
                    drain_deadline,
                ) {
                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                }
                pending_holds.clear();
                break;
            }
        };

        if read == 0 {
            if let Some(wt) = compute_write_timeout(
                idle_timeout,
                authenticated,
                pre_auth_deadline,
                drain_deadline,
            ) {
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
            }
            pending_holds.clear();
            break;
        }

        if line.len() > MAX_LINE_BYTES {
            let response = RpcResponse::err(
                String::new(),
                "FRAME_TOO_LARGE",
                format!("request exceeds {MAX_LINE_BYTES} byte limit"),
            );
            let _ = append_response(&mut write_buf, &response, max_response_bytes);
            if let Some(wt) = compute_write_timeout(
                idle_timeout,
                authenticated,
                pre_auth_deadline,
                drain_deadline,
            ) {
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
            }
            pending_holds.clear();
            break;
        }

        let trimmed = line.trim();
        if trimmed.is_empty() {
            line.clear();
            consecutive_blank_lines = consecutive_blank_lines.saturating_add(1);
            if consecutive_blank_lines >= MAX_CONSECUTIVE_BLANK_LINES {
                if let Some(wt) = compute_write_timeout(
                    idle_timeout,
                    authenticated,
                    pre_auth_deadline,
                    drain_deadline,
                ) {
                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                }
                pending_holds.clear();
                break;
            }
            if !write_buf.is_empty() && reader.buffer().is_empty() {
                let Some(wt) = compute_write_timeout(
                    idle_timeout,
                    authenticated,
                    pre_auth_deadline,
                    drain_deadline,
                ) else {
                    pending_holds.clear();
                    break;
                };
                flush_write_buf(reader.get_mut(), &mut write_buf, wt).await?;
                pending_holds.clear();
            }
            continue;
        }

        // The hold stays alive until the response is flushed: a module can count the reply's bytes until then.
        let (response, hold) = match registry.dispatch_frame_held(trimmed).await {
            Ok(dispatched) => dispatched,
            Err(error) => {
                // A peer that does not speak NDJSON RPC (for example an HTTP request sent to this port) gets one
                // error and then the connection ends, so no later line of its input runs as an RPC frame.
                let response = RpcResponse::err(
                    String::new(),
                    "MALFORMED_JSON",
                    format!("invalid JSON request: {error}"),
                );
                let _ = append_response(&mut write_buf, &response, max_response_bytes);
                if let Some(wt) = compute_write_timeout(
                    idle_timeout,
                    authenticated,
                    pre_auth_deadline,
                    drain_deadline,
                ) {
                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                }
                pending_holds.clear();
                break;
            }
        };
        line.clear();

        // Capture the server's single shared global drain deadline if shutdown occurred during RPC execution.
        let shutting_down =
            sync_shutdown_deadline(&shutdown, &mut shutdown_closed, &mut drain_deadline).is_some();

        let is_unauthorized = response
            .error
            .as_ref()
            .is_some_and(|err| err.code == "UNAUTHORIZED");

        append_response(&mut write_buf, &response, max_response_bytes)?;
        drop(response);
        if let Some(h) = hold {
            pending_holds.push(h);
        }

        let flush_now = is_unauthorized
            || shutting_down
            || reader.buffer().is_empty()
            || write_buf.len() >= CONNECTION_BUFFER_BYTES;
        if flush_now {
            let Some(wt) = compute_write_timeout(
                idle_timeout,
                authenticated,
                pre_auth_deadline,
                drain_deadline,
            ) else {
                pending_holds.clear();
                break;
            };
            flush_write_buf(reader.get_mut(), &mut write_buf, wt).await?;
            pending_holds.clear();
        }

        if is_unauthorized {
            // Never reset `consecutive_blank_lines` on UNAUTHORIZED: only authenticated frames earn a reset.
            consecutive_auth_failures = consecutive_auth_failures.saturating_add(1);
            if consecutive_auth_failures >= MAX_AUTH_FAILURES_PER_CONNECTION {
                break;
            }
        } else {
            authenticated = true;
            consecutive_auth_failures = 0;
            consecutive_blank_lines = 0;
        }

        if line.capacity() > MAX_RETAINED_BUFFER_BYTES {
            line = String::with_capacity(CONNECTION_BUFFER_BYTES);
        }
        if write_buf.is_empty() && write_buf.capacity() > MAX_RETAINED_BUFFER_BYTES {
            write_buf = Vec::with_capacity(CONNECTION_BUFFER_BYTES);
        }
    }

    Ok(())
}

struct BoundedFrameWriter<'a> {
    buf: &'a mut Vec<u8>,
    start_len: usize,
    max_frame_bytes: usize,
}

impl io::Write for BoundedFrameWriter<'_> {
    fn write(&mut self, data: &[u8]) -> io::Result<usize> {
        let written = self.buf.len().saturating_sub(self.start_len);
        // Reserve 1 byte for the trailing '\n' delimiter.
        if written.saturating_add(data.len()).saturating_add(1) > self.max_frame_bytes {
            return Err(io::Error::new(
                io::ErrorKind::WriteZero,
                "serialized response exceeds max_response_bytes",
            ));
        }
        self.buf.extend_from_slice(data);
        Ok(data.len())
    }

    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

fn append_response(
    write_buf: &mut Vec<u8>,
    response: &RpcResponse,
    max_response_bytes: usize,
) -> io::Result<()> {
    let max_response_bytes = effective_max_response_bytes(max_response_bytes);
    let start_len = write_buf.len();
    let mut writer = BoundedFrameWriter {
        buf: write_buf,
        start_len,
        max_frame_bytes: max_response_bytes,
    };

    match serde_json::to_writer(&mut writer, response) {
        Ok(()) => {
            write_buf.push(b'\n');
            Ok(())
        }
        Err(error) => {
            write_buf.truncate(start_len);
            if error.io_error_kind() == Some(io::ErrorKind::WriteZero) {
                let fallback = RpcResponse::err(
                    response.id.clone(),
                    "RESPONSE_TOO_LARGE",
                    format!("response exceeds {max_response_bytes} byte limit"),
                );
                let mut fallback_writer = BoundedFrameWriter {
                    buf: write_buf,
                    start_len,
                    max_frame_bytes: max_response_bytes,
                };
                if serde_json::to_writer(&mut fallback_writer, &fallback).is_err() {
                    write_buf.truncate(start_len);
                    let minimal =
                        RpcResponse::err(String::new(), "RESPONSE_TOO_LARGE", "response too large");
                    let mut minimal_writer = BoundedFrameWriter {
                        buf: write_buf,
                        start_len,
                        max_frame_bytes: max_response_bytes,
                    };
                    serde_json::to_writer(&mut minimal_writer, &minimal)
                        .map_err(|err| io::Error::new(io::ErrorKind::InvalidData, err))?;
                }
                write_buf.push(b'\n');
                Ok(())
            } else {
                Err(io::Error::new(io::ErrorKind::InvalidData, error))
            }
        }
    }
}

async fn flush_write_buf<W>(
    writer: &mut W,
    write_buf: &mut Vec<u8>,
    timeout: Duration,
) -> io::Result<()>
where
    W: AsyncWrite + Unpin,
{
    if write_buf.is_empty() {
        return Ok(());
    }
    let result = tokio::time::timeout(timeout, async {
        writer.write_all(write_buf).await?;
        writer.flush().await?;
        Ok::<(), io::Error>(())
    })
    .await
    .map_err(|_| io::Error::new(io::ErrorKind::TimedOut, "sidecar response write timed out"))?;
    write_buf.clear();
    result
}
