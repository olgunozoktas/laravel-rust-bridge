<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Tests\Support;

use RuntimeException;

final class Endpoints
{
    /**
     * Returns a tcp:// endpoint on 127.0.0.1 that refuses connections: the port was bound, then released.
     */
    public static function closedTcp(): string
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (! is_resource($server)) {
            throw new RuntimeException('Could not bind a local port: '.$errstr);
        }

        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return 'tcp://'.$name;
    }

    /** Starts tests/Support/scripted_sidecar.php and waits for its READY line. */
    public static function scripted(): ProcessHelper
    {
        return ProcessHelper::startAndWaitReady([PHP_BINARY, __DIR__.'/scripted_sidecar.php']);
    }
}
