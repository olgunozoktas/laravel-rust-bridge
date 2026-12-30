<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

use Closure;
use InvalidArgumentException;
use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

/**
 * Writes many NDJSON request frames on one socket and collects the reply lines at the same time.
 *
 * It writes and reads in one `stream_select()` loop on a non-blocking socket. A blocking "write all, then read all"
 * can deadlock: when the replies fill the socket buffers, the sidecar stops reading, and PHP waits on its write.
 */
final class PipelinedExchange
{
    /** Maximum allowed timeout in seconds (24 hours), preventing 64-bit nanosecond int overflow. */
    public const MAX_TIMEOUT_SECONDS = 86_400.0;

    /** Maximum allowed timeout in milliseconds (24 hours). */
    public const MAX_TIMEOUT_MS = 86_400_000;

    /** Default aggregate byte cap across all response lines of one pipelined batch (64 MiB). */
    public const DEFAULT_MAX_BATCH_RESPONSE_BYTES = 64 * 1024 * 1024;

    /** Hard upper ceiling on a single pipelined response line (256 MiB), matching SidecarTransport. */
    public const MAX_ALLOWED_RESPONSE_BYTES = 256 * 1024 * 1024;

    /** Hard upper ceiling on aggregate response bytes across one pipelined batch (512 MiB). */
    public const MAX_ALLOWED_BATCH_RESPONSE_BYTES = 512 * 1024 * 1024;

    /** Bytes read per `fread()` call. */
    private const READ_CHUNK_BYTES = 65_536;

    /** Maximum slice written per non-blocking `fwrite()` call, bounding peak write buffer memory to 64 KiB. */
    private const WRITE_CHUNK_BYTES = 65_536;

    /** Reusable error-handler closure shared across pipelined exchanges (zero per-batch closure allocations). */
    private static ?Closure $ioErrorHandler = null;

    /** Latest stream warning captured inside the active run(). */
    private static ?string $lastIoWarning = null;

    /**
     * Clamps the maximum response line length to `[1, MAX_ALLOWED_RESPONSE_BYTES]` (`256 MiB`, formally verified by AnTT).
     *
     * @antt requires: maxLineBytes >= 0
     * @antt ensures: result >= 1 && result <= 268435456
     */
    public static function effectiveLineLimit(int $maxLineBytes): int
    {
        if ($maxLineBytes < 1) {
            return 1;
        }

        return $maxLineBytes > 268_435_456 ? 268_435_456 : $maxLineBytes;
    }

    /**
     * Floors sub-second remaining microseconds to at least 1 us so stream_select never polls zero-timeout (formally verified by AnTT).
     *
     * @antt requires: micros >= 0 && micros <= 999999
     * @antt ensures: result >= 1 && result >= micros && result <= 999999
     */
    public static function clampMicros(int $micros): int
    {
        return $micros < 1 ? 1 : $micros;
    }

    /**
     * Converts a bounded timeout in milliseconds (1..=86_400_000) to nanoseconds without 64-bit integer overflow (formally verified by AnTT).
     *
     * @antt requires: timeoutMs >= 1 && timeoutMs <= 86400000
     * @antt ensures: result >= 1000000 && result <= 86400000000000
     */
    public static function timeoutBudgetNs(int $timeoutMs): int
    {
        return $timeoutMs * 1_000_000;
    }

    /**
     * Computes remaining coalesce capacity in the current write buffer without exceeding `$maxChunk` bytes
     * (formally verified by AnTT).
     *
     * @antt requires: currentLen >= 0 && maxChunk >= 1 && currentLen <= maxChunk
     * @antt ensures: result >= 0 && result <= maxChunk && (currentLen + result) == maxChunk
     */
    public static function remainingCoalesceBytes(int $currentLen, int $maxChunk): int
    {
        return $maxChunk - $currentLen;
    }

    /**
     * Returns the bounded coalesced write length after optionally appending `$nextFrameLen` within `$maxChunk`
     * (formally verified by AnTT).
     *
     * @antt requires: currentLen >= 0 && nextFrameLen >= 0 && nextFrameLen <= 4194304 && maxChunk >= 1 && maxChunk <= 65536 && currentLen <= maxChunk
     * @antt ensures: result >= currentLen && result <= maxChunk
     */
    public static function coalescedWriteLength(int $currentLen, int $nextFrameLen, int $maxChunk): int
    {
        return $nextFrameLen <= ($maxChunk - $currentLen)
            ? $currentLen + $nextFrameLen
            : $currentLen;
    }

    /**
     * Validates that a timeout/cooldown in seconds is finite, strictly positive, and <= 86_400.0 seconds.
     */
    public static function validateTimeoutSeconds(float $seconds, string $label): void
    {
        if (! is_finite($seconds)) {
            throw new InvalidArgumentException(sprintf('%s must be a finite float.', $label));
        }

        if ($seconds <= 0.0 || $seconds > self::MAX_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                '%s must be greater than 0 and at most %.1f seconds.',
                $label,
                self::MAX_TIMEOUT_SECONDS,
            ));
        }
    }

    /**
     * Converts a validated timeout in seconds to a strictly positive nanosecond budget.
     */
    public static function computeTimeoutBudgetNs(float $timeoutSeconds): int
    {
        $timeoutMs = max(1, min(self::MAX_TIMEOUT_MS, (int) round($timeoutSeconds * 1_000)));

        return self::timeoutBudgetNs($timeoutMs);
    }

    /**
     * Detects whether a captured stream I/O warning indicates `EINTR` (errno 4), across English,
     * localized libc strings, `[4]`, and `errno=4` formatting.
     */
    public static function isInterruptedSystemCall(?string $warningMessage): bool
    {
        if ($warningMessage === null || $warningMessage === '') {
            return false;
        }

        return stripos($warningMessage, 'Interrupted system call') !== false
            || str_contains($warningMessage, '[4]')
            || (bool) preg_match('/\berrno\s*=\s*4\b/i', $warningMessage)
            || (bool) preg_match('/\bEINTR\b/i', $warningMessage);
    }

    /**
     * Detects whether a `stream_select()` warning indicates the OS `FD_SETSIZE` (1024) descriptor limit.
     */
    public static function isFdSetSizeError(?string $warningMessage): bool
    {
        if ($warningMessage === null || $warningMessage === '') {
            return false;
        }

        return stripos($warningMessage, 'FD_SETSIZE') !== false;
    }

    /**
     * Returns the complete reply lines (each with its "\n") in arrival order, and why the exchange stopped early:
     *
     * - `timeout`: total monotonic wall-clock budget `$timeoutSeconds` elapsed.
     * - `closed`: the sidecar closed the connection (or the socket failed) before all replies arrived.
     * - `too_large`: a single reply line passed `$maxLineBytes`.
     * - `batch_too_large`: aggregate response bytes across the batch passed `$maxBatchResponseBytes`.
     *
     * It keeps at most one line per frame: a byte after the last expected reply makes `clean` `false`, and is dropped.
     * So the memory it uses stays under `min(count($frames) * $maxLineBytes, $maxBatchResponseBytes)` plus one chunk.
     *
     * `clean` is `false` when the socket holds data that no request asked for or when not all request
     * frames were fully written: the caller must close it.
     *
     * @param  resource  $stream  a connected, blocking stream; it is blocking again when this method returns.
     * @param  list<string>  $frames  request frames, each ending in "\n".
     * @return array{lines: list<string>, stop: 'timeout'|'closed'|'too_large'|'batch_too_large'|null, clean: bool}
     */
    public static function run(
        $stream,
        #[\SensitiveParameter]
        array $frames,
        int $maxLineBytes,
        float $timeoutSeconds,
        int $maxBatchResponseBytes = self::DEFAULT_MAX_BATCH_RESPONSE_BYTES,
    ): array {
        self::validateTimeoutSeconds($timeoutSeconds, 'PipelinedExchange timeoutSeconds');

        if ($maxLineBytes > self::MAX_ALLOWED_RESPONSE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'PipelinedExchange maxLineBytes must be at most %d.',
                self::MAX_ALLOWED_RESPONSE_BYTES,
            ));
        }

        if ($maxBatchResponseBytes < 1 || $maxBatchResponseBytes > self::MAX_ALLOWED_BATCH_RESPONSE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'PipelinedExchange maxBatchResponseBytes must be between 1 and %d.',
                self::MAX_ALLOWED_BATCH_RESPONSE_BYTES,
            ));
        }

        $frameCount = count($frames);
        $limit = self::effectiveLineLimit(max(0, $maxLineBytes));
        $totalBudgetNs = self::computeTimeoutBudgetNs($timeoutSeconds);
        $deadlineNs = hrtime(true) + $totalBudgetNs;

        // Stream directly from $frames[$frameIdx] (coalescing only up to 64 KiB per write)
        // to avoid implode('', $frames) peak memory doubling on large batches.
        $frameIdx = 0;
        $frameOffset = 0;
        $zeroWrites = 0;

        $lines = [];
        $totalResponseBytes = 0;
        $buffer = '';
        $canWrite = true;
        $stop = null;
        $unexpectedBytes = false;
        $usePollingFallback = false;
        $pollBackoffUs = 100;

        stream_set_blocking($stream, false);
        self::$ioErrorHandler ??= static function (int $severity, string $message): bool {
            self::$lastIoWarning = $message;

            return true;
        };
        $previousIoWarning = self::$lastIoWarning;
        self::$lastIoWarning = null;
        set_error_handler(self::$ioErrorHandler);

        try {
            while (count($lines) < $frameCount) {
                $remainingNs = $deadlineNs - hrtime(true);
                if ($remainingNs <= 0) {
                    $stop = 'timeout';
                    break;
                }

                $shouldWrite = $canWrite && $frameIdx < $frameCount;
                $readReady = true;
                $writeReady = $shouldWrite;

                if (! $usePollingFallback) {
                    $seconds = intdiv($remainingNs, 1_000_000_000);
                    $microseconds = intdiv($remainingNs % 1_000_000_000, 1_000);
                    if ($seconds === 0) {
                        $microseconds = self::clampMicros($microseconds);
                    }

                    $read = [$stream];
                    $write = $shouldWrite ? [$stream] : [];
                    $except = null;

                    self::$lastIoWarning = null;
                    $ready = stream_select($read, $write, $except, $seconds, $microseconds);

                    if ($ready === false) {
                        if (self::isInterruptedSystemCall(self::$lastIoWarning)) {
                            // Retry EINTR cleanly under the shared monotonic $deadlineNs without clobbering error_get_last().
                            continue;
                        }
                        if (self::isFdSetSizeError(self::$lastIoWarning)) {
                            // Switch to bounded non-blocking polling when the socket FD exceeds FD_SETSIZE (1024).
                            $usePollingFallback = true;
                        } else {
                            $stop = 'closed';
                            break;
                        }
                    } elseif ($ready === 0) {
                        $stop = 'timeout';
                        break;
                    } else {
                        $readReady = $read !== [];
                        $writeReady = $write !== [];
                    }
                }

                $madeProgress = false;

                if ($writeReady) {
                    $frame = $frames[$frameIdx];
                    $remainingInFrame = strlen($frame) - $frameOffset;

                    if ($remainingInFrame > self::WRITE_CHUNK_BYTES) {
                        $chunk = substr($frame, $frameOffset, self::WRITE_CHUNK_BYTES);
                    } else {
                        $chunk = $frameOffset === 0 ? $frame : substr($frame, $frameOffset);
                        $nextIdx = $frameIdx + 1;
                        while (
                            $nextIdx < $frameCount
                            && strlen($frames[$nextIdx]) <= self::remainingCoalesceBytes(strlen($chunk), self::WRITE_CHUNK_BYTES)
                        ) {
                            $chunk .= $frames[$nextIdx];
                            $nextIdx++;
                        }
                    }

                    self::$lastIoWarning = null;
                    $written = fwrite($stream, $chunk);
                    if (($written === false || $written === 0) && self::isInterruptedSystemCall(self::$lastIoWarning)) {
                        // EINTR on fwrite: keep $canWrite enabled and retry cleanly under $deadlineNs.
                        $madeProgress = true;
                    } elseif ($written === false || ($written === 0 && (feof($stream) || (! $usePollingFallback && ++$zeroWrites >= 3)))) {
                        // The peer closed its side or the socket is unwriteable: stop writing and drain any replies
                        // already sent for earlier frames, then fast-fail rather than stalling until $timeoutSeconds.
                        $canWrite = false;
                    } elseif ($written > 0) {
                        $madeProgress = true;
                        $zeroWrites = 0;
                        $advance = $written;
                        while ($advance > 0 && $frameIdx < $frameCount) {
                            $rem = strlen($frames[$frameIdx]) - $frameOffset;
                            if ($advance >= $rem) {
                                $advance -= $rem;
                                $frameIdx++;
                                $frameOffset = 0;
                            } else {
                                $frameOffset += $advance;
                                $advance = 0;
                            }
                        }
                    }
                }

                if ($readReady) {
                    // Read until the socket has no more bytes: one stream_select() call per burst of replies, not per chunk.
                    // Check $deadlineNs inside the loop so a continuously readable peer cannot extend past timeoutSeconds.
                    // Break immediately on non-EINTR fread() === false (I/O error) so we never busy-spin when feof() stays false.
                    $receivedBytes = false;
                    $readError = false;
                    while (true) {
                        if (hrtime(true) >= $deadlineNs) {
                            $stop = 'timeout';
                            break 2;
                        }

                        self::$lastIoWarning = null;
                        $chunk = fread($stream, self::READ_CHUNK_BYTES);
                        if ($chunk === false) {
                            if (self::isInterruptedSystemCall(self::$lastIoWarning)) {
                                continue;
                            }
                            $readError = true;
                            break;
                        }
                        if ($chunk === '') {
                            break;
                        }

                        $receivedBytes = true;
                        $madeProgress = true;
                        $scanFrom = strlen($buffer);
                        $buffer .= $chunk;
                        $lineStart = 0;

                        while (($newline = strpos($buffer, "\n", $scanFrom)) !== false) {
                            $lineLen = $newline - $lineStart + 1;
                            if ($lineLen > $limit) {
                                $stop = 'too_large';
                                break 3;
                            }
                            if (($totalResponseBytes + $lineLen) > $maxBatchResponseBytes) {
                                $stop = 'batch_too_large';
                                break 3;
                            }

                            $lines[] = substr($buffer, $lineStart, $lineLen);
                            $totalResponseBytes += $lineLen;
                            $lineStart = $newline + 1;
                            $scanFrom = $lineStart;

                            // Each frame has its reply: keep no more lines. Bytes after it belong to no request.
                            if (count($lines) === $frameCount) {
                                $unexpectedBytes = $lineStart < strlen($buffer);
                                $buffer = '';
                                break 3;
                            }
                        }

                        if ($lineStart > 0) {
                            $buffer = (string) substr($buffer, $lineStart);
                        }
                        if (strlen($buffer) > $limit) {
                            $stop = 'too_large';
                            break 2;
                        }
                        if (($totalResponseBytes + strlen($buffer)) > $maxBatchResponseBytes) {
                            $stop = 'batch_too_large';
                            break 2;
                        }
                    }

                    if ($readError || (! $receivedBytes && feof($stream))) {
                        $stop = 'closed';
                        break;
                    }
                }

                // Fast-fail once writes aborted and every reply for already-transmitted frames has been drained.
                if (! $canWrite && count($lines) < $frameCount) {
                    $maxPossibleReplies = $frameIdx + ($frameOffset > 0 ? 1 : 0);
                    if (count($lines) >= $maxPossibleReplies) {
                        $stop = 'closed';
                        break;
                    }
                }

                if ($usePollingFallback && count($lines) < $frameCount) {
                    if ($madeProgress) {
                        $pollBackoffUs = 100;
                    } else {
                        $remUs = intdiv(max(0, $deadlineNs - hrtime(true)), 1_000);
                        if ($remUs <= 0) {
                            $stop = 'timeout';
                            break;
                        }
                        usleep(min($pollBackoffUs, $remUs));
                        $pollBackoffUs = min(5_000, $pollBackoffUs * 2);
                    }
                }
            }
        } finally {
            restore_error_handler();
            self::$lastIoWarning = $previousIoWarning;
            if (is_resource($stream)) {
                stream_set_blocking($stream, true);
            }
        }

        $allWritten = $frameIdx === $frameCount && $frameOffset === 0;
        $clean = $stop === null && $allWritten && ! $unexpectedBytes && $buffer === '' && count($lines) === $frameCount;

        return ['lines' => $lines, 'stop' => $stop, 'clean' => $clean];
    }

    /**
     * The error of the first call without a reply, from the reason why the exchange stopped.
     *
     * @param  'timeout'|'closed'|'too_large'|'batch_too_large'|null  $stop
     */
    public static function stopFailure(
        ?string $stop,
        string $endpoint,
        float $timeoutSeconds,
        int $maxLineBytes,
        SidecarCall $call,
        ?int $maxBatchResponseBytes = null,
    ): SidecarTransportException {
        return match ($stop) {
            'timeout' => SidecarTransportException::timeout($endpoint, $timeoutSeconds, $call->module, $call->action),
            'too_large' => SidecarTransportException::protocolError($endpoint, sprintf(
                'Response line exceeds the %d byte limit (rust_bridge.sidecar.max_response_bytes).',
                $maxLineBytes,
            )),
            'batch_too_large' => SidecarTransportException::protocolError($endpoint, sprintf(
                'Pipelined batch responses exceed the %d byte limit (rust_bridge.sidecar.max_batch_response_bytes).',
                $maxBatchResponseBytes ?? self::DEFAULT_MAX_BATCH_RESPONSE_BYTES,
            )),
            default => SidecarTransportException::protocolError(
                $endpoint,
                'Sidecar closed the connection before it answered this call.',
            ),
        };
    }

    /** The error of each call after the first failed one: the connection is gone or out of step. */
    public static function unansweredFailure(string $endpoint): SidecarTransportException
    {
        return SidecarTransportException::protocolError(
            $endpoint,
            'No reply: an earlier call of this pipelined batch failed on the connection. The sidecar may have run this call.',
        );
    }

    /** The non-transport error for downstream calls aborted after an earlier caller-induced rejection closed the socket. */
    public static function abortedInBatchFailure(string $endpoint, string $reason): SidecarTransportException
    {
        return SidecarTransportException::abortedInBatch($endpoint, $reason);
    }
}
