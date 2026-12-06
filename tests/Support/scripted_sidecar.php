<?php

declare(strict_types=1);

/**
 * Local NDJSON sidecar stub for the SidecarTransport hardening tests. The request's action picks the answer:
 *
 * - "ok": a normal reply; `result.conn` is the number of the connection that answered.
 * - "wrong_id": a reply with another request's id.
 * - "partial": half a reply with no newline, then the connection closes.
 * - "huge": one valid reply line of `payload.bytes` bytes.
 * - "huge_open": `payload.bytes` bytes with no newline, then a wait of `payload.ms` milliseconds before the close.
 * - "extra": a normal reply and `payload.lines` more lines of `payload.bytes` bytes in one write; no request asked for them.
 * - "rejected": the sidecar's own MALFORMED_JSON reply (empty id), then the connection closes.
 * - "rpc_error": an error reply with this request's id (`payload.code`, `payload.message`; both optional).
 * - "no_result": a success reply without a `result` object.
 * - "scalar": a JSON string in place of an object.
 * - "malformed": a line that is not JSON.
 * - "close": no reply; the connection closes.
 * - "slow": a normal reply after `payload.ms` milliseconds.
 * - "echo": a normal reply; `result.raw` is the request line as the stub received it.
 * - "health": a `system.health`-like reply: sidecar_version 9.9.9, protocol_version 1, modules ["stub-module"].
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
        if ($action === 'close') {
            break;
        }
        if ($action === 'huge_open') {
            fwrite($client, str_repeat('x', (int) ($req['payload']['bytes'] ?? 0)));
            fflush($client);
            usleep(1000 * (int) ($req['payload']['ms'] ?? 0));
            break;
        }
        if ($action === 'rpc_error') {
            $error = array_filter([
                'code' => $req['payload']['code'] ?? null,
                'message' => $req['payload']['message'] ?? null,
            ], static fn ($value): bool => $value !== null);
            $reply = ['id' => $id, 'ok' => false];
            if ($error !== []) {
                $reply['error'] = $error;
            }
            fwrite($client, json_encode($reply, JSON_THROW_ON_ERROR)."\n");
            continue;
        }
        if ($action === 'no_result') {
            fwrite($client, json_encode(['id' => $id, 'ok' => true], JSON_THROW_ON_ERROR)."\n");
            continue;
        }
        if ($action === 'scalar') {
            fwrite($client, "\"just a string\"\n");
            continue;
        }
        if ($action === 'malformed') {
            fwrite($client, "{not json\n");
            continue;
        }
        if ($action === 'slow') {
            usleep(1000 * (int) ($req['payload']['ms'] ?? 0));
        }

        $reply = ['id' => $action === 'wrong_id' ? 'stale' : $id, 'ok' => true, 'result' => ['conn' => $connNum]];
        if ($action === 'health') {
            $reply['result'] += ['sidecar_version' => '9.9.9', 'protocol_version' => 1, 'modules' => ['stub-module']];
        }
        if ($action === 'echo') {
            $reply['result']['raw'] = rtrim($line, "\n");
        }
        if ($action === 'huge') {
            $reply['result']['pad'] = str_repeat('x', (int) ($req['payload']['bytes'] ?? 0));
        }
        $out = json_encode($reply, JSON_THROW_ON_ERROR)."\n";
        if ($action === 'extra') {
            $out .= str_repeat(str_repeat('j', (int) ($req['payload']['bytes'] ?? 10))."\n", (int) ($req['payload']['lines'] ?? 0));
        }
        @fwrite($client, $out);
        fflush($client);
    }
    fclose($client);
}
