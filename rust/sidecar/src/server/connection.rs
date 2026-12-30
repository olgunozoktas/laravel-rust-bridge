//! One client connection of the sidecar server: bounded NDJSON frames, idle timeout, pre-auth deadline,
//! watch-based graceful shutdown drain, dispatch, and the limits that close a connection
//! (oversized frame, malformed JSON, repeated auth failures, blank lines).

use std::io;
use std::pin::Pin;
use std::sync::Arc;
use std::task::{Context, Poll};
use std::time::Duration;

use tokio::io::{AsyncBufRead, AsyncBufReadExt, AsyncRead, AsyncWrite, AsyncWriteExt, ReadBuf};
use tokio::sync::watch;

#[cfg(test)]
use super::DEFAULT_MAX_RESPONSE_BYTES;
use super::{GRACEFUL_DRAIN_TIMEOUT, MAX_LINE_BYTES};
use crate::auth::{zeroize_bytes, zeroize_slice};
use crate::protocol::{ModuleRegistry, RpcResponse, WireResponse};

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

/// Hard upper ceiling on maximum serialized NDJSON response frame size (256 MiB), matching PHP
/// `SidecarTransport::MAX_ALLOWED_RESPONSE_BYTES` and bounding per-connection memory growth.
pub const MAX_ALLOWED_RESPONSE_BYTES: usize = 256 * 1024 * 1024;

/// Maximum bounded capacity argument accepted by [`next_write_buf_capacity`] (512 MiB), guaranteeing
/// `current_cap * 2` cannot overflow even on 32-bit targets.
const MAX_BOUNDED_WRITE_BUF_CAP: usize = 512 * 1024 * 1024;

/// Clamps `max_response_bytes` to `[MIN_MAX_RESPONSE_BYTES, MAX_ALLOWED_RESPONSE_BYTES]`
/// (`512..=268_435_456`, formally verified by AnTT).
///
/// @antt ensures: result >= 512 && result <= 268435456
#[must_use]
pub const fn effective_max_response_bytes(requested: usize) -> usize {
    if requested < 512 {
        512
    } else if requested > 268_435_456 {
        268_435_456
    } else {
        requested
    }
}

const _: () = assert!(MIN_MAX_RESPONSE_BYTES == 512);
const _: () = assert!(MAX_ALLOWED_RESPONSE_BYTES == 268_435_456);

/// Computes remaining payload byte capacity inside [`BoundedFrameWriter`] after reserving 1 byte
/// for the trailing `\n` delimiter (formally verified by AnTT).
///
/// @antt requires: max_frame_bytes >= 1 && written + 1 <= max_frame_bytes
/// @antt ensures: result <= max_frame_bytes && result + written <= max_frame_bytes
#[must_use]
pub const fn bounded_frame_remaining_capacity(max_frame_bytes: usize, written: usize) -> usize {
    (max_frame_bytes - 1) - written
}

/// Clamps a connection's write timeout against remaining pre-auth or shutdown-drain budget
/// (formally verified by AnTT).
///
/// @antt requires: idle_ms >= 1 && cap_ms >= 1
/// @antt ensures: result >= 1 && result <= idle_ms && result <= cap_ms
#[must_use]
pub const fn effective_write_timeout_ms(idle_ms: u64, cap_ms: u64) -> u64 {
    if cap_ms < idle_ms { cap_ms } else { idle_ms }
}

/// Computes the next [`LineBuf`] capacity capped at `max_bytes` so an unauthenticated oversized
/// frame never triggers an 8 MiB doubled heap allocation (formally verified by AnTT).
///
/// @antt requires: needed >= 1 && max_bytes >= 1 && max_bytes <= 4194304 && needed <= max_bytes && current_cap <= max_bytes
/// @antt ensures: result >= needed && result <= max_bytes
#[must_use]
pub const fn next_line_buf_capacity(current_cap: usize, needed: usize, max_bytes: usize) -> usize {
    let doubled = current_cap * 2;
    let capped = if doubled > max_bytes {
        max_bytes
    } else {
        doubled
    };
    if needed > capped { needed } else { capped }
}

const _: () = assert!(MAX_LINE_BYTES == 4_194_304);

/// Computes the next `write_buf` capacity capped at `max_cap` (`start_len + max_frame_bytes`) so
/// serializing a near-limit response frame never triggers a 2x heap doubling allocation
/// (formally verified by AnTT).
///
/// @antt requires: needed >= 1 && max_cap >= 1 && max_cap <= 536870912 && needed <= max_cap && current_cap <= max_cap
/// @antt ensures: result >= needed && result <= max_cap
#[must_use]
pub const fn next_write_buf_capacity(current_cap: usize, needed: usize, max_cap: usize) -> usize {
    let doubled = current_cap * 2;
    let capped = if doubled > max_cap { max_cap } else { doubled };
    if needed > capped { needed } else { capped }
}

const _: () = assert!(MAX_BOUNDED_WRITE_BUF_CAP == 536_870_912);

/// Buffered reader that volatile-zeroizes consumed bytes immediately and scrubs its entire fixed
/// heap buffer on [`Drop`] whenever sidecar shared-secret authentication is enabled.
pub(super) struct ZeroizingBufReader<R> {
    inner: R,
    buf: Box<[u8]>,
    pos: usize,
    cap: usize,
    zeroize: bool,
}

impl<R> ZeroizingBufReader<R> {
    pub(super) fn with_capacity(capacity: usize, inner: R, zeroize: bool) -> Self {
        Self {
            inner,
            buf: vec![0u8; capacity.max(1)].into_boxed_slice(),
            pos: 0,
            cap: 0,
            zeroize,
        }
    }

    pub(super) fn buffer(&self) -> &[u8] {
        &self.buf[self.pos..self.cap]
    }

    pub(super) fn get_mut(&mut self) -> &mut R {
        &mut self.inner
    }

    #[cfg(test)]
    pub(super) fn raw_backing_slice(&self) -> &[u8] {
        &self.buf
    }
}

impl<R> Drop for ZeroizingBufReader<R> {
    fn drop(&mut self) {
        if self.zeroize {
            zeroize_slice(&mut self.buf);
        }
    }
}

impl<R: AsyncRead + Unpin> AsyncRead for ZeroizingBufReader<R> {
    fn poll_read(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
        buf: &mut ReadBuf<'_>,
    ) -> Poll<io::Result<()>> {
        if self.pos == self.cap && buf.remaining() >= self.buf.len() {
            return Pin::new(&mut self.inner).poll_read(cx, buf);
        }
        let avail = match self.as_mut().poll_fill_buf(cx) {
            Poll::Ready(Ok(avail)) => avail,
            Poll::Ready(Err(err)) => return Poll::Ready(Err(err)),
            Poll::Pending => return Poll::Pending,
        };
        let to_copy = avail.len().min(buf.remaining());
        buf.put_slice(&avail[..to_copy]);
        self.consume(to_copy);
        Poll::Ready(Ok(()))
    }
}

impl<R: AsyncRead + Unpin> AsyncBufRead for ZeroizingBufReader<R> {
    fn poll_fill_buf(self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<io::Result<&[u8]>> {
        let this = self.get_mut();
        if this.pos >= this.cap {
            this.pos = 0;
            this.cap = 0;
            let mut read_buf = ReadBuf::new(&mut this.buf);
            match Pin::new(&mut this.inner).poll_read(cx, &mut read_buf) {
                Poll::Ready(Ok(())) => {
                    this.cap = read_buf.filled().len();
                }
                Poll::Ready(Err(err)) => return Poll::Ready(Err(err)),
                Poll::Pending => return Poll::Pending,
            }
        }
        Poll::Ready(Ok(&this.buf[this.pos..this.cap]))
    }

    fn consume(self: Pin<&mut Self>, amt: usize) {
        let this = self.get_mut();
        let new_pos = this.pos.saturating_add(amt).min(this.cap);
        if this.zeroize && new_pos > this.pos {
            zeroize_slice(&mut this.buf[this.pos..new_pos]);
        }
        this.pos = new_pos;
        if this.pos == this.cap {
            this.pos = 0;
            this.cap = 0;
        }
    }
}

/// Per-connection NDJSON byte buffer that volatile-zeroizes its bytes before clearing, growing,
/// shrinking, or dropping whenever sidecar shared-secret authentication is enabled.
pub(super) struct LineBuf {
    pub(super) inner: Vec<u8>,
    zeroize: bool,
}

impl LineBuf {
    pub(super) fn with_capacity(capacity: usize, zeroize: bool) -> Self {
        Self {
            inner: Vec::with_capacity(capacity.min(MAX_LINE_BYTES)),
            zeroize,
        }
    }

    pub(super) fn extend_from_slice(&mut self, data: &[u8]) {
        if data.is_empty() {
            return;
        }
        let needed = self.inner.len().saturating_add(data.len());
        if needed > self.inner.capacity() {
            let new_cap = if needed <= MAX_LINE_BYTES && self.inner.capacity() <= MAX_LINE_BYTES {
                next_line_buf_capacity(self.inner.capacity(), needed, MAX_LINE_BYTES)
            } else {
                needed
            };
            if self.zeroize {
                let mut new_buf = Vec::with_capacity(new_cap);
                new_buf.extend_from_slice(&self.inner);
                zeroize_bytes(&mut self.inner);
                self.inner = new_buf;
            } else {
                self.inner
                    .reserve_exact(new_cap.saturating_sub(self.inner.len()));
            }
        }
        self.inner.extend_from_slice(data);
    }

    pub(super) fn clear(&mut self) {
        if self.zeroize {
            zeroize_bytes(&mut self.inner);
        } else {
            self.inner.clear();
        }
    }

    fn shrink_if_oversized(&mut self) {
        if self.inner.capacity() > MAX_RETAINED_BUFFER_BYTES {
            self.clear();
            self.inner = Vec::with_capacity(CONNECTION_BUFFER_BYTES);
        }
    }
}

impl Drop for LineBuf {
    fn drop(&mut self) {
        if self.zeroize {
            zeroize_bytes(&mut self.inner);
        }
    }
}

/// Outcome of one cancel-safe bounded NDJSON line read into [`LineBuf`].
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum ReadLineOutcome {
    /// Read `n` bytes (either terminating on `b'\n'` or hitting clean EOF).
    Read(usize),
    /// Frame exceeded `max_bytes` before terminating on `b'\n'`; `line_buf` never grew past `max_bytes`.
    Exceeded,
}

/// Cancel-safe bounded NDJSON line reader into [`LineBuf`]: reads at most `max_bytes` total bytes
/// up to and including `b'\n'`, volatile-zeroizing consumed slices in [`ZeroizingBufReader`] and
/// any replaced backing buffer on [`LineBuf`] growth. Detects overflow once `line_buf` reaches
/// `max_bytes` without `b'\n'` and another byte arrives, avoiding doubled allocations past `max_bytes`.
async fn read_line_into<R: AsyncRead + Unpin>(
    reader: &mut ZeroizingBufReader<R>,
    line_buf: &mut LineBuf,
    max_bytes: usize,
) -> io::Result<ReadLineOutcome> {
    let mut total = 0usize;
    loop {
        let remaining = max_bytes.saturating_sub(line_buf.inner.len());
        let avail = reader.fill_buf().await?;
        if avail.is_empty() {
            return Ok(ReadLineOutcome::Read(total));
        }
        if remaining == 0 {
            return Ok(ReadLineOutcome::Exceeded);
        }
        let window = &avail[..avail.len().min(remaining)];
        let (consume_len, found_nl) = match window.iter().position(|&b| b == b'\n') {
            Some(idx) => (idx + 1, true),
            None => (window.len(), false),
        };
        line_buf.extend_from_slice(&window[..consume_len]);
        Pin::new(&mut *reader).consume(consume_len);
        total += consume_len;
        if found_nl {
            return Ok(ReadLineOutcome::Read(total));
        }
        if line_buf.inner.len() >= max_bytes && !reader.buffer().is_empty() {
            return Ok(ReadLineOutcome::Exceeded);
        }
    }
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

#[cfg(test)]
pub(super) async fn handle_connection_with_timeouts<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
    pre_auth_timeout: Duration,
    shutdown: watch::Receiver<Option<tokio::time::Instant>>,
    max_response_bytes: usize,
) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    handle_connection_inner(
        stream,
        registry,
        idle_timeout,
        pre_auth_timeout,
        shutdown,
        max_response_bytes,
    )
    .await
}

pub(super) async fn handle_connection_with_limit<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
    shutdown: watch::Receiver<Option<tokio::time::Instant>>,
    max_response_bytes: usize,
) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    handle_connection_inner(
        stream,
        registry,
        idle_timeout,
        PRE_AUTH_TIMEOUT,
        shutdown,
        max_response_bytes,
    )
    .await
}

async fn handle_connection_inner<S>(
    stream: S,
    registry: Arc<ModuleRegistry>,
    idle_timeout: Duration,
    pre_auth_timeout: Duration,
    mut shutdown: watch::Receiver<Option<tokio::time::Instant>>,
    max_response_bytes: usize,
) -> io::Result<()>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    // A connection runs its requests one after another (read a line, then write its answer), so one
    // `ZeroizingBufReader` owns the whole stream and writes pass through it. `tokio::io::split` would add a
    // lock to each read and each write, while `ZeroizingBufReader` volatile-zeroizes consumed/dropped auth bytes.
    let auth_enabled = registry.is_auth_enabled();
    let mut reader =
        ZeroizingBufReader::with_capacity(CONNECTION_BUFFER_BYTES, stream, auth_enabled);
    let mut line_buf = LineBuf::with_capacity(4096, auth_enabled);
    let mut write_buf = Vec::with_capacity(4096);
    let mut pending_holds = Vec::new();
    let mut consecutive_auth_failures: u8 = 0;
    let mut consecutive_blank_lines: u8 = 0;
    let mut authenticated = !auth_enabled;
    let pre_auth_deadline = tokio::time::Instant::now() + pre_auth_timeout.min(idle_timeout);
    let mut drain_deadline: Option<tokio::time::Instant> = None;
    let mut shutdown_closed = false;
    let max_response_bytes = effective_max_response_bytes(max_response_bytes);

    loop {
        if let Some(dl) =
            sync_shutdown_deadline(&shutdown, &mut shutdown_closed, &mut drain_deadline)
        {
            // Only finish already-complete buffered frames on shutdown; abort idle sockets and incomplete partial lines.
            if !line_buf.inner.ends_with(b"\n") && !reader.buffer().contains(&b'\n') {
                if let Some(wt) =
                    compute_write_timeout(idle_timeout, authenticated, pre_auth_deadline, Some(dl))
                {
                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                }
                line_buf.clear();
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
                line_buf.clear();
                pending_holds.clear();
                break;
            }
            remaining
        };
        if let Some(dl) = drain_deadline {
            let rem = dl.saturating_duration_since(tokio::time::Instant::now());
            if rem.is_zero() {
                line_buf.clear();
                pending_holds.clear();
                break;
            }
            read_timeout = read_timeout.min(rem);
        }

        let mut read_bytes = line_buf.inner.len();
        let mut frame_too_large = false;
        if !line_buf.inner.ends_with(b"\n") {
            // Strictly cap frame allocation to MAX_LINE_BYTES without ever allocating an 8 MiB
            // doubled buffer. `read_line_into` is cancel-safe under `tokio::select!`, zeroizes
            // consumed/grown buffers, and detects overflow BEFORE UTF-8 validation.
            let read_result = if drain_deadline.is_some() {
                tokio::time::timeout(
                    read_timeout,
                    read_line_into(&mut reader, &mut line_buf, MAX_LINE_BYTES),
                )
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
                            if !line_buf.inner.ends_with(b"\n") && !reader.buffer().contains(&b'\n') {
                                if let Some(wt) = compute_write_timeout(
                                    idle_timeout,
                                    authenticated,
                                    pre_auth_deadline,
                                    Some(dl),
                                ) {
                                    let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                                }
                                line_buf.clear();
                                pending_holds.clear();
                                break;
                            }
                        }
                        continue;
                    }
                    res = tokio::time::timeout(
                        read_timeout,
                        read_line_into(&mut reader, &mut line_buf, MAX_LINE_BYTES),
                    ) => res,
                }
            };

            match read_result {
                Ok(Ok(ReadLineOutcome::Read(bytes))) => {
                    read_bytes = bytes;
                }
                Ok(Ok(ReadLineOutcome::Exceeded)) => {
                    frame_too_large = true;
                }
                Ok(Err(error)) => {
                    if let Some(wt) = compute_write_timeout(
                        idle_timeout,
                        authenticated,
                        pre_auth_deadline,
                        drain_deadline,
                    ) {
                        let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                    }
                    line_buf.clear();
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
                    line_buf.clear();
                    pending_holds.clear();
                    break;
                }
            }
        }

        // Enforce MAX_LINE_BYTES BEFORE UTF-8 validation so oversized frames splitting a multi-byte
        // UTF-8 sequence always produce `FRAME_TOO_LARGE`.
        if frame_too_large || line_buf.inner.len() > MAX_LINE_BYTES {
            line_buf.clear();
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

        // Close cleanly on EOF OR on an unterminated NDJSON frame (missing trailing `\n`):
        // never execute a truncated/partial frame if the peer dropped the connection mid-write.
        if read_bytes == 0 || !line_buf.inner.ends_with(b"\n") {
            if let Some(wt) = compute_write_timeout(
                idle_timeout,
                authenticated,
                pre_auth_deadline,
                drain_deadline,
            ) {
                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
            }
            line_buf.clear();
            pending_holds.clear();
            break;
        }

        let line_str = match std::str::from_utf8(&line_buf.inner) {
            Ok(text) => text,
            Err(error) => {
                line_buf.clear();
                let response = RpcResponse::err(
                    String::new(),
                    "MALFORMED_JSON",
                    format!("invalid UTF-8 in JSON request: {error}"),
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

        let trimmed = line_str.trim();
        if trimmed.is_empty() {
            line_buf.clear();
            line_buf.shrink_if_oversized();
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

        // Parse envelope & verify auth synchronously so raw frame auth bytes in `line_buf` can be
        // volatile-zeroized BEFORE awaiting any slow async module future.
        let prepared = match registry.prepare_wire_dispatch(trimmed) {
            Ok(prepared) => prepared,
            Err(error) => {
                line_buf.clear();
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

        // Scrub/clear and shrink oversized raw line buffers immediately BEFORE awaiting any slow async module future.
        line_buf.clear();
        line_buf.shrink_if_oversized();

        // Never trap already-completed pipelined replies (or their response-budget holds) behind a
        // subsequent slow async module RPC.
        if matches!(
            prepared,
            crate::protocol::PreparedWireDispatch::Async { .. }
        ) && !write_buf.is_empty()
        {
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

        // Bound in-flight dispatch against the global `drain_deadline` if shutdown is already active
        // OR arrives while the RPC module is executing, ensuring graceful drain never stalls past deadline.
        let dispatch_outcome = {
            let dispatch_fut = registry.execute_prepared_wire_dispatch(prepared);
            tokio::pin!(dispatch_fut);

            if let Some(dl) = drain_deadline {
                tokio::time::timeout_at(dl, &mut dispatch_fut).await
            } else {
                tokio::select! {
                    biased;
                    res = &mut dispatch_fut => Ok(res),
                    changed = shutdown.changed() => {
                        if changed.is_err() {
                            shutdown_closed = true;
                        }
                        if let Some(dl) = sync_shutdown_deadline(
                            &shutdown,
                            &mut shutdown_closed,
                            &mut drain_deadline,
                        ) {
                            tokio::time::timeout_at(dl, &mut dispatch_fut).await
                        } else {
                            Ok(dispatch_fut.await)
                        }
                    }
                }
            }
        };

        let Ok(dispatch_result) = dispatch_outcome else {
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
        };

        // The hold stays alive until the response is flushed: a module can count the reply's bytes until then.
        let (response, hold) = match dispatch_result {
            Ok(dispatched) => dispatched,
            Err(error) => {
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

        // Capture the server's single shared global drain deadline if shutdown occurred during RPC execution.
        let shutting_down =
            sync_shutdown_deadline(&shutdown, &mut shutdown_closed, &mut drain_deadline).is_some();

        let is_unauthorized = response.is_unauthorized();
        let is_invalid_request_id = response.is_invalid_request_id();

        // Promote authenticated BEFORE compute_write_timeout() so a valid authenticated first RPC
        // whose handler ran >= PRE_AUTH_TIMEOUT (5s) uses `idle_timeout` instead of dropping its reply.
        if !is_unauthorized && !is_invalid_request_id {
            authenticated = true;
            consecutive_auth_failures = 0;
            consecutive_blank_lines = 0;
        }

        let mut force_flush_error = false;
        let used_empty_id_fallback = match append_wire_response(
            &mut write_buf,
            &response,
            max_response_bytes,
        ) {
            Ok(fallback) => {
                drop(response);
                fallback
            }
            Err(error) if error.kind() == io::ErrorKind::InvalidData => {
                // Rare slow path for custom handle_raw_held modules that emitted pretty-printed
                // JSON containing raw CR/LF: compact via serde_json::Value into strictly one line.
                if let WireResponse::Raw(raw_resp) = response {
                    let (compacted, is_error_frame) = if raw_resp.result.get().len()
                        > max_response_bytes
                    {
                        (
                            RpcResponse::err(
                                raw_resp.id,
                                "RESPONSE_TOO_LARGE",
                                format!(
                                    "sidecar response exceeds maximum frame size of {max_response_bytes} bytes"
                                ),
                            ),
                            true,
                        )
                    } else {
                        match serde_json::from_str::<serde_json::Value>(raw_resp.result.get()) {
                            Ok(val) => (RpcResponse::ok(raw_resp.id, val), false),
                            Err(_) => (
                                RpcResponse::err(
                                    raw_resp.id,
                                    "SERIALIZATION_ERROR",
                                    "module raw JSON response contained unescaped CR/LF",
                                ),
                                true,
                            ),
                        }
                    };
                    match append_response(&mut write_buf, &compacted, max_response_bytes) {
                        Ok(fallback) => {
                            force_flush_error = is_error_frame;
                            fallback
                        }
                        Err(append_err) => {
                            let minimal = RpcResponse::err(
                                String::new(),
                                "SERIALIZATION_ERROR",
                                "failed to serialize sidecar response",
                            );
                            let _ = append_response(&mut write_buf, &minimal, max_response_bytes);
                            if let Some(wt) = compute_write_timeout(
                                idle_timeout,
                                authenticated,
                                pre_auth_deadline,
                                drain_deadline,
                            ) {
                                let _ = flush_write_buf(reader.get_mut(), &mut write_buf, wt).await;
                            }
                            pending_holds.clear();
                            return Err(append_err);
                        }
                    }
                } else {
                    let fallback_err = RpcResponse::err(
                        response.id().to_owned(),
                        "SERIALIZATION_ERROR",
                        "failed to serialize sidecar response",
                    );
                    if append_response(&mut write_buf, &fallback_err, max_response_bytes).is_err() {
                        let minimal = RpcResponse::err(
                            String::new(),
                            "SERIALIZATION_ERROR",
                            "failed to serialize sidecar response",
                        );
                        let _ = append_response(&mut write_buf, &minimal, max_response_bytes);
                    }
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
            }
            Err(error) => {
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
        };
        let has_hold = hold.is_some();
        if let Some(h) = hold {
            pending_holds.push(h);
        }

        let flush_now = is_unauthorized
            || is_invalid_request_id
            || used_empty_id_fallback
            || force_flush_error
            || has_hold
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

        if is_invalid_request_id || used_empty_id_fallback {
            // Mirror FRAME_TOO_LARGE and MALFORMED_JSON (and PHP SidecarTransport::REQUEST_REJECTION_CODES):
            // close the connection after flushing any empty-id rejection/fallback frame.
            break;
        }

        if is_unauthorized {
            // Never reset `consecutive_blank_lines` on UNAUTHORIZED: only authenticated frames earn a reset.
            consecutive_auth_failures = consecutive_auth_failures.saturating_add(1);
            if consecutive_auth_failures >= MAX_AUTH_FAILURES_PER_CONNECTION {
                break;
            }
        }

        line_buf.shrink_if_oversized();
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
        let max_payload = self.max_frame_bytes.saturating_sub(1);
        let written = self.buf.len().saturating_sub(self.start_len);
        if written > max_payload {
            return Err(io::Error::new(
                io::ErrorKind::WriteZero,
                "serialized response exceeds max_response_bytes",
            ));
        }
        let remaining = bounded_frame_remaining_capacity(self.max_frame_bytes, written);
        if data.len() > remaining {
            return Err(io::Error::new(
                io::ErrorKind::WriteZero,
                "serialized response exceeds max_response_bytes",
            ));
        }
        if data.iter().any(|&b| b == b'\n' || b == b'\r') {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                "NDJSON response frame payload cannot contain raw CR/LF bytes",
            ));
        }
        let needed = self.buf.len().saturating_add(data.len());
        if needed > self.buf.capacity() {
            let max_cap = self.start_len.saturating_add(self.max_frame_bytes);
            // Reserve 1 extra byte for the trailing '\n' when growing near `max_cap` so the final
            // push(b'\n') never triggers a second allocation or 2x Vec doubling.
            let needed_with_nl = needed.saturating_add(1).min(max_cap);
            let target_cap = if needed_with_nl <= max_cap
                && self.buf.capacity() <= max_cap
                && max_cap <= MAX_BOUNDED_WRITE_BUF_CAP
            {
                next_write_buf_capacity(self.buf.capacity(), needed_with_nl, max_cap)
            } else {
                needed_with_nl
            };
            self.buf
                .reserve_exact(target_cap.saturating_sub(self.buf.len()));
        }
        self.buf.extend_from_slice(data);
        Ok(data.len())
    }

    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

fn push_frame_newline(write_buf: &mut Vec<u8>) {
    if write_buf.len() == write_buf.capacity() {
        write_buf.reserve_exact(1);
    }
    write_buf.push(b'\n');
}

fn append_response(
    write_buf: &mut Vec<u8>,
    response: &RpcResponse,
    max_response_bytes: usize,
) -> io::Result<bool> {
    append_serializable_response(write_buf, &response.id, response, max_response_bytes)
}

pub(super) fn append_wire_response(
    write_buf: &mut Vec<u8>,
    response: &WireResponse,
    max_response_bytes: usize,
) -> io::Result<bool> {
    let effective_limit = effective_max_response_bytes(max_response_bytes);
    if let WireResponse::Raw(raw) = response {
        // Exact JSON envelope overhead for `{"id":"","ok":true,"result":}\n` is 30 bytes.
        const RAW_ENVELOPE_OVERHEAD: usize = 30;
        let payload_len = raw.result.get().len();
        let min_frame_bytes = RAW_ENVELOPE_OVERHEAD
            .saturating_add(raw.id.len())
            .saturating_add(payload_len);
        // Only pre-reserve when the frame can fit within `effective_limit`; oversized frames fail
        // immediately in `BoundedFrameWriter::write` without allocating a throwaway buffer.
        if min_frame_bytes <= effective_limit {
            let id_escaped_upper = if raw.id.bytes().all(|b| b >= 0x20 && b != b'"' && b != b'\\') {
                raw.id.len()
            } else {
                raw.id.len().saturating_mul(6)
            };
            let exact_upper = RAW_ENVELOPE_OVERHEAD
                .saturating_add(id_escaped_upper)
                .saturating_add(payload_len)
                .min(effective_limit);
            let target_len = write_buf.len().saturating_add(exact_upper);
            if target_len > write_buf.capacity() {
                write_buf.reserve_exact(exact_upper);
            }
        }
    }
    append_serializable_response(write_buf, response.id(), response, effective_limit)
}

/// Appends one NDJSON response frame into `write_buf` within `max_response_bytes`.
///
/// Returns `Ok(true)` if the Tier-3 minimal empty-id `RESPONSE_TOO_LARGE` fallback was emitted
/// (signaling the connection loop to flush and close cleanly, matching PHP `REQUEST_REJECTION_CODES`).
fn append_serializable_response<T: serde::Serialize>(
    write_buf: &mut Vec<u8>,
    response_id: &str,
    response: &T,
    max_response_bytes: usize,
) -> io::Result<bool> {
    let max_response_bytes = effective_max_response_bytes(max_response_bytes);
    let start_len = write_buf.len();
    let mut writer = BoundedFrameWriter {
        buf: write_buf,
        start_len,
        max_frame_bytes: max_response_bytes,
    };

    match serde_json::to_writer(&mut writer, response) {
        Ok(()) => {
            push_frame_newline(write_buf);
            Ok(false)
        }
        Err(error) => {
            write_buf.truncate(start_len);
            if error.io_error_kind() == Some(io::ErrorKind::WriteZero) {
                let fallback = RpcResponse::err(
                    response_id.to_owned(),
                    "RESPONSE_TOO_LARGE",
                    format!("response exceeds {max_response_bytes} byte limit"),
                );
                let mut fallback_writer = BoundedFrameWriter {
                    buf: write_buf,
                    start_len,
                    max_frame_bytes: max_response_bytes,
                };
                let mut used_empty_id_fallback = false;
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
                    used_empty_id_fallback = true;
                }
                push_frame_newline(write_buf);
                Ok(used_empty_id_fallback)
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
