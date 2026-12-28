<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Sidecar;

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

    /** Maximum slice written per non-blocking `fwrite()` call, avoiding O(N^2) copies on large batches. */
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
        $frameCount = count($frames);
        $limit = self::effectiveLineLimit(max(0, $maxLineBytes));
        $totalBudgetNs = max(1_000_000, (int) round(max(0.001, $timeoutSeconds) * 1_000_000_000));
        $deadlineNs = hrtime(true) + $totalBudgetNs;

        // Coalesce all frames into one contiguous buffer so small/medium batches flush in a single fwrite() syscall.
        $writeBuf = implode('', $frames);
        $writeTotal = strlen($writeBuf);
        $writeOffset = 0;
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
                $write = $canWrite && $writeOffset < $writeTotal ? [$stream] : [];
                $except = null;

                $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
                if ($ready === false) {
                    $stop = 'closed';
                    break;
                }
                if ($ready === 0) {
                    $stop = 'timeout';
                    break;
                }

                if ($write !== []) {
                    $chunk = ($writeOffset === 0 && $writeTotal <= self::WRITE_CHUNK_BYTES)
                        ? $writeBuf
                        : substr($writeBuf, $writeOffset, self::WRITE_CHUNK_BYTES);
                    $written = @fwrite($stream, $chunk);
                    if ($written === false || ($written === 0 && (feof($stream) || ++$zeroWrites >= 3))) {
                        // The peer closed its side or the socket is unwriteable: stop writing and drain any remaining replies.
                        $canWrite = false;
                    } elseif ($written > 0) {
                        $zeroWrites = 0;
                        $writeOffset += $written;
                    }
                }

                if ($read === []) {
                    continue;
                }

                // Read until the socket has no more bytes: one stream_select() call per burst of replies, not per chunk.
                // The loop ends at the last expected reply, so it never keeps more than one line per frame.
                $receivedBytes = false;
                while (($chunk = @fread($stream, self::READ_CHUNK_BYTES)) !== false && $chunk !== '') {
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

                if (! $receivedBytes && feof($stream)) {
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
}
