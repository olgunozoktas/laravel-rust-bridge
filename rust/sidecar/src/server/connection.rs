//! One client connection of the sidecar server: bounded NDJSON frames, idle timeout, dispatch, and the limits that
//! close a connection (oversized frame, malformed JSON, repeated auth failures, blank lines).

use std::io;
use std::sync::Arc;
use std::time::Duration;

use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt, BufReader};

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

pub(super) async fn handle_connection<S>(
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
            let _ = write_response(
                reader.get_mut(),
                &mut write_buf,
                &response,
                idle_timeout,
                true,
            )
            .await;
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

        // The hold stays alive until the response is written: a module can count the reply's bytes until then.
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
                let _ = write_response(
                    reader.get_mut(),
                    &mut write_buf,
                    &response,
                    idle_timeout,
                    true,
                )
                .await;
                break;
            }
        };

        let is_unauthorized = response
            .error
            .as_ref()
            .is_some_and(|err| err.code == "UNAUTHORIZED");

        let flush_now = is_unauthorized || reader.buffer().is_empty();
        write_response(
            reader.get_mut(),
            &mut write_buf,
            &response,
            idle_timeout,
            flush_now,
        )
        .await?;
        drop(response);
        drop(hold);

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
    timeout: Duration,
    flush: bool,
) -> io::Result<()>
where
    W: AsyncWrite + Unpin,
{
    write_buf.clear();
    serde_json::to_writer(&mut *write_buf, response)
        .map_err(|error| io::Error::new(io::ErrorKind::InvalidData, error))?;
    write_buf.push(b'\n');
    tokio::time::timeout(timeout, async {
        writer.write_all(write_buf).await?;
        if flush {
            writer.flush().await?;
        }
        Ok::<(), io::Error>(())
    })
    .await
    .map_err(|_| io::Error::new(io::ErrorKind::TimedOut, "sidecar response write timed out"))?
}
