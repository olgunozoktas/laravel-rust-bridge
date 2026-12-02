<?php

declare(strict_types=1);

/**
 * Deterministic local NDJSON sidecar stub for testing SidecarTransport idempotent-only retry.
 *
 * Behaviour on each accepted connection:
 * - Frame 1 on connection #1 (action "warmup"): replies ok.
 * - Frame 2 on connection #1 (any action): records the action in $counts and IMMEDIATELY closes
 *   the socket without replying, simulating a mid-flight disconnect after the server received the frame.
 * - Any subsequent connection: records the action in $counts and replies ok with `counts` snapshot.
 */

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (! is_resource($server)) {
    fwrite(STDERR, "Failed to bind mock sidecar: {$errstr}\n");
    exit(1);
}

$address = (string) stream_socket_get_name($server, false);
echo "READY tcp://{$address}\n";
fflush(STDOUT);

$counts = [];
$connNum = 0;

while (true) {
    $client = @stream_socket_accept($server, 15.0);
    if (! is_resource($client)) {
        break;
    }

    $connNum++;
    $framesOnConn = 0;

    while (($line = fgets($client)) !== false) {
        $framesOnConn++;
        $req = json_decode($line, true);
        if (! is_array($req)) {
            break;
        }

        $id = (string) ($req['id'] ?? '');
        $action = (string) ($req['action'] ?? '');
        $counts[$action] = ($counts[$action] ?? 0) + 1;

        // Simulate a reused persistent socket dropping after receiving the 2nd frame on connection #1.
        if ($connNum === 1 && $framesOnConn === 2) {
            fclose($client);
            break;
        }

        $reply = [
            'id' => $id,
            'ok' => true,
            'result' => [
                'conn' => $connNum,
                'counts' => $counts,
            ],
        ];
        fwrite($client, json_encode($reply, JSON_THROW_ON_ERROR)."\n");
        fflush($client);
    }

    if (is_resource($client)) {
        fclose($client);
    }
}
