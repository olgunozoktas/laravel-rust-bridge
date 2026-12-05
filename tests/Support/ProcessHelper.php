<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Tests\Support;

use RuntimeException;

final class ProcessHelper
{
    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function __construct(
        private $process,
        private array $pipes,
        public readonly string $readyEndpoint,
    ) {}

    /**
     * @param  list<string>  $command
     */
    public static function startAndWaitReady(array $command, float $timeoutSeconds = 10.0): self
    {
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Failed to start process: '.implode(' ', $command));
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + $timeoutSeconds;
        $stdoutBuffer = '';
        $stderrBuffer = '';

        while (microtime(true) < $deadline) {
            $chunk = fread($pipes[1], 4096);
            if (is_string($chunk) && $chunk !== '') {
                $stdoutBuffer .= $chunk;
                if (preg_match('/^READY\s+(\S+)/m', $stdoutBuffer, $matches) === 1) {
                    return new self($process, $pipes, $matches[1]);
                }
            }

            $errChunk = fread($pipes[2], 4096);
            if (is_string($errChunk) && $errChunk !== '') {
                $stderrBuffer .= $errChunk;
            }

            $status = proc_get_status($process);
            if (! $status['running']) {
                break;
            }

            usleep(10_000);
        }

        $stderrBuffer .= (string) stream_get_contents($pipes[2]);
        proc_terminate($process);
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        proc_close($process);

        throw new RuntimeException(sprintf(
            'Process did not emit READY within %.1fs. Command: %s. Stdout: %s Stderr: %s',
            $timeoutSeconds,
            implode(' ', $command),
            trim($stdoutBuffer),
            trim($stderrBuffer),
        ));
    }

    /** Returns the process ID while the process runs, so a benchmark can read its CPU time. */
    public function pid(): ?int
    {
        if (! is_resource($this->process)) {
            return null;
        }

        $status = proc_get_status($this->process);

        return $status['running'] ? (int) $status['pid'] : null;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            @fclose($this->pipes[1]);
            @fclose($this->pipes[2]);
            proc_close($this->process);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
