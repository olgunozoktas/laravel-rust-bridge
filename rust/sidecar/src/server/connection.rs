//! One client connection of the sidecar server: bounded NDJSON frames, idle timeout, pre-auth deadline,
//! watch-based graceful shutdown drain, dispatch, and the limits that close a connection
//! (oversized frame, malformed JSON, repeated auth failures, blank lines).

use std::io;
use std::sync::Arc;
use std::time::Duration;

use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::sync::watch;

use super::MAX_LINE_BYTES;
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

pub(super) async fn handle_connection<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
    mut shutdown: watch::Receiver<bool>,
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

    loop {
        if *shutdown.borrow() && reader.buffer().is_empty() && line.is_empty() {
            let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
            pending_holds.clear();
            break;
        }

        let read_timeout = if authenticated {
            idle_timeout
        } else {
            let remaining =
                pre_auth_deadline.saturating_duration_since(tokio::time::Instant::now());
            if remaining.is_zero() {
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
                pending_holds.clear();
                break;
            }
            remaining
        };

        // Strictly cap frame allocation to MAX_LINE_BYTES + 1 before reading from the socket.
        let max_remaining = (MAX_LINE_BYTES + 1).saturating_sub(line.len()) as u64;
        let read_result = if *shutdown.borrow() {
            tokio::time::timeout(read_timeout, async {
                let mut bounded = (&mut reader).take(max_remaining);
                bounded.read_line(&mut line).await
            })
            .await
        } else {
            tokio::select! {
                biased;
                _ = shutdown.changed() => {
                    if *shutdown.borrow() && reader.buffer().is_empty() && line.is_empty() {
                        let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
                        pending_holds.clear();
                        break;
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
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
                pending_holds.clear();
                return Err(error);
            }
            Err(_) => {
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
                pending_holds.clear();
                break;
            }
        };

        if read == 0 {
            let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
            pending_holds.clear();
            break;
        }

        if line.len() > MAX_LINE_BYTES {
            let response = RpcResponse::err(
                String::new(),
                "FRAME_TOO_LARGE",
                format!("request exceeds {MAX_LINE_BYTES} byte limit"),
            );
            let _ = append_response(&mut write_buf, &response);
            let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
            pending_holds.clear();
            break;
        }

        let trimmed = line.trim();
        if trimmed.is_empty() {
            line.clear();
            consecutive_blank_lines = consecutive_blank_lines.saturating_add(1);
            if consecutive_blank_lines >= MAX_CONSECUTIVE_BLANK_LINES {
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
                pending_holds.clear();
                break;
            }
            if !write_buf.is_empty() && reader.buffer().is_empty() {
                flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await?;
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
                let _ = append_response(&mut write_buf, &response);
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await;
                pending_holds.clear();
                break;
            }
        };
        line.clear();

        let is_unauthorized = response
            .error
            .as_ref()
            .is_some_and(|err| err.code == "UNAUTHORIZED");

        append_response(&mut write_buf, &response)?;
        drop(response);
        if let Some(h) = hold {
            pending_holds.push(h);
        }

        let flush_now = is_unauthorized
            || *shutdown.borrow()
            || reader.buffer().is_empty()
            || write_buf.len() >= CONNECTION_BUFFER_BYTES;
        if flush_now {
            flush_write_buf(reader.get_mut(), &mut write_buf, idle_timeout).await?;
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

fn append_response(write_buf: &mut Vec<u8>, response: &RpcResponse) -> io::Result<()> {
    serde_json::to_writer(&mut *write_buf, response)
        .map_err(|error| io::Error::new(io::ErrorKind::InvalidData, error))?;
    write_buf.push(b'\n');
    Ok(())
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
