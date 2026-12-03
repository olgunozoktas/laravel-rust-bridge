<?php

declare(strict_types=1);

/**
 * Local NDJSON sidecar stub for the SidecarTransport hardening tests. The request's action picks the answer:
 *
 * - "ok": a normal reply; `result.conn` is the number of the connection that answered.
 * - "wrong_id": a reply with another request's id.
 * - "partial": half a reply with no newline, then the connection closes.
 * - "huge": one valid reply line of `payload.bytes` bytes.
 * - "rejected": the sidecar's own MALFORMED_JSON reply (empty id), then the connection closes.
 */
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (! is_resource($server)) {
    fwrite(STDERR, "Failed to bind scripted sidecar: {$errstr}\n");
    exit(1);
}

echo 'READY tcp://'.stream_socket_get_name($server, false)."\n";
fflush(STDOUT);

$connNum = 0;
while (is_resource($client = @stream_socket_accept($server, 15.0))) {
    $connNum++;
    while (($line = fgets($client)) !== false) {
        $req = json_decode($line, true);
        $id = (string) ($req['id'] ?? '');
        $action = (string) ($req['action'] ?? '');

        if ($action === 'partial') {
            fwrite($client, '{"id":"'.$id.'","ok":true');
            break;
        }
        if ($action === 'rejected') {
            fwrite($client, '{"id":"","ok":false,"error":{"code":"MALFORMED_JSON","message":"invalid JSON request"}}'."\n");
            break;
        }

        $reply = ['id' => $action === 'wrong_id' ? 'stale' : $id, 'ok' => true, 'result' => ['conn' => $connNum]];
        if ($action === 'huge') {
            $reply['result']['pad'] = str_repeat('x', (int) ($req['payload']['bytes'] ?? 0));
        }
        fwrite($client, json_encode($reply, JSON_THROW_ON_ERROR)."\n");
        fflush($client);
    }
    fclose($client);
}
