<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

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
    /** Bytes read per `fread()` call. */
    private const READ_CHUNK_BYTES = 65_536;

    /** Maximum slice written per non-blocking `fwrite()` call, bounding peak write buffer memory to 64 KiB. */
    private const WRITE_CHUNK_BYTES = 65_536;

    /**
     * Floors the maximum response line length to at least 1 byte (formally verified by AnTT).
     *
     * @antt requires: maxLineBytes >= 0
     * @antt ensures: result >= 1 && result >= maxLineBytes
     */
    public static function effectiveLineLimit(int $maxLineBytes): int
    {
        return $maxLineBytes < 1 ? 1 : $maxLineBytes;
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
     * Returns the complete reply lines (each with its "\n") in arrival order, and why the exchange stopped early:
     *
     * - `timeout`: no byte was written or read for `$timeoutSeconds`.
     * - `closed`: the sidecar closed the connection (or the socket failed) before all replies arrived.
     * - `too_large`: a reply line passed `$maxLineBytes`.
     *
     * It keeps at most one line per frame: a byte after the last expected reply makes `clean` `false`, and is dropped.
     * So the memory it uses stays under `count($frames) * $maxLineBytes` plus one chunk.
     *
     * `clean` is `false` when the socket holds data that no request asked for: the caller must close it.
     *
     * @param  resource  $stream  a connected, blocking stream; it is blocking again when this method returns.
     * @param  list<string>  $frames  request frames, each ending in "\n".
     * @return array{lines: list<string>, stop: 'timeout'|'closed'|'too_large'|null, clean: bool}
     */
    public static function run($stream, array $frames, int $maxLineBytes, float $timeoutSeconds): array
    {
        if (! is_finite($timeoutSeconds)) {
            throw new InvalidArgumentException('PipelinedExchange timeoutSeconds must be a finite float.');
        }

        $frameCount = count($frames);
        $limit = self::effectiveLineLimit(max(0, $maxLineBytes));
        $totalBudgetNs = max(1_000_000, (int) round(max(0.001, $timeoutSeconds) * 1_000_000_000));
        $deadlineNs = hrtime(true) + $totalBudgetNs;

        // Stream directly from $frames[$frameIdx] (coalescing only up to 64 KiB per write)
        // to avoid implode('', $frames) peak memory doubling on large batches.
        $frameIdx = 0;
        $frameOffset = 0;
        $zeroWrites = 0;

        $lines = [];
        $buffer = '';
        $canWrite = true;
        $stop = null;
        $unexpectedBytes = false;

        stream_set_blocking($stream, false);

        try {
            while (count($lines) < $frameCount) {
                $remainingNs = $deadlineNs - hrtime(true);
                if ($remainingNs <= 0) {
                    $stop = 'timeout';
                    break;
                }
                $seconds = intdiv($remainingNs, 1_000_000_000);
                $microseconds = intdiv($remainingNs % 1_000_000_000, 1_000);
                if ($seconds === 0) {
                    $microseconds = self::clampMicros($microseconds);
                }

                $read = [$stream];
                $write = $canWrite && $frameIdx < $frameCount ? [$stream] : [];
                $except = null;

                error_clear_last();
                $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
                if ($ready === false) {
                    $lastError = error_get_last();
                    if (is_array($lastError) && stripos($lastError['message'], 'Interrupted system call') !== false) {
                        // Retry EINTR cleanly under the shared monotonic $deadlineNs.
                        continue;
                    }
                    $stop = 'closed';
                    break;
                }
                if ($ready === 0) {
                    $stop = 'timeout';
                    break;
                }

                if ($write !== []) {
                    $frame = $frames[$frameIdx];
                    $remainingInFrame = strlen($frame) - $frameOffset;

                    if ($remainingInFrame > self::WRITE_CHUNK_BYTES) {
                        $chunk = substr($frame, $frameOffset, self::WRITE_CHUNK_BYTES);
                    } else {
                        $chunk = $frameOffset === 0 ? $frame : substr($frame, $frameOffset);
                        $nextIdx = $frameIdx + 1;
                        while ($nextIdx < $frameCount && (strlen($chunk) + strlen($frames[$nextIdx])) <= self::WRITE_CHUNK_BYTES) {
                            $chunk .= $frames[$nextIdx];
                            $nextIdx++;
                        }
                    }

                    $written = @fwrite($stream, $chunk);
                    if ($written === false || ($written === 0 && (feof($stream) || ++$zeroWrites >= 3))) {
                        // The peer closed its side or the socket is unwriteable: stop writing and drain any remaining replies.
                        $canWrite = false;
                    } elseif ($written > 0) {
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

                if ($read === []) {
                    continue;
                }

                // Read until the socket has no more bytes: one stream_select() call per burst of replies, not per chunk.
                // Break immediately on fread() === false (I/O error) so we never busy-spin when feof() stays false.
                $receivedBytes = false;
                $readError = false;
                while (true) {
                    $chunk = @fread($stream, self::READ_CHUNK_BYTES);
                    if ($chunk === false) {
                        $readError = true;
                        break;
                    }
                    if ($chunk === '') {
                        break;
                    }

                    $receivedBytes = true;
                    $scanFrom = strlen($buffer);
                    $buffer .= $chunk;
                    $lineStart = 0;

                    while (($newline = strpos($buffer, "\n", $scanFrom)) !== false) {
                        if (($newline - $lineStart + 1) > $limit) {
                            $stop = 'too_large';
                            break 3;
                        }
                        $lines[] = substr($buffer, $lineStart, $newline - $lineStart + 1);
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
                }

                if ($readError || (! $receivedBytes && feof($stream))) {
                    $stop = 'closed';
                    break;
                }
            }
        } finally {
            if (is_resource($stream)) {
                stream_set_blocking($stream, true);
            }
        }

        $clean = $stop === null && ! $unexpectedBytes && $buffer === '' && count($lines) === $frameCount;

        return ['lines' => $lines, 'stop' => $stop, 'clean' => $clean];
    }

    /**
     * The error of the first call without a reply, from the reason why the exchange stopped.
     *
     * @param  'timeout'|'closed'|'too_large'|null  $stop
     */
    public static function stopFailure(
        ?string $stop,
        string $endpoint,
        float $timeoutSeconds,
        int $maxLineBytes,
        SidecarCall $call,
    ): SidecarTransportException {
        return match ($stop) {
            'timeout' => SidecarTransportException::timeout($endpoint, $timeoutSeconds, $call->module, $call->action),
            'too_large' => SidecarTransportException::protocolError($endpoint, sprintf(
                'Response line exceeds the %d byte limit (rust_bridge.sidecar.max_response_bytes).',
                $maxLineBytes,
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
