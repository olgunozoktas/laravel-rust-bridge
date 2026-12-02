<?php

declare(strict_types=1);

/**
 * Non-blocking concurrent local HTTP test server using stream_select().
 *
 * Supports:
 *   GET  /delay/{ms}/{id}   Sleeps {ms} concurrently without blocking other requests, returns JSON.
 *   POST /echo              Returns 201 JSON echoing method, custom headers, and body.
 *   GET  /status/{code}     Returns the requested HTTP status code.
 */
$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (! is_resource($server)) {
    fwrite(STDERR, "Failed to bind local test HTTP server: [{$errno}] {$errstr}\n");
    exit(1);
}

stream_set_blocking($server, false);
$address = stream_socket_get_name($server, false);
fwrite(STDOUT, "READY http://{$address}\n");
fflush(STDOUT);

/** @var array<int, array{socket: resource, buffer: string, parsed: bool, send_at: float|null, response: string}> $clients */
$clients = [];

while (true) {
    $read = [$server];
    $write = [];
    $except = null;
    $now = microtime(true);

    foreach ($clients as $id => $client) {
        if (! $client['parsed']) {
            $read[] = $client['socket'];
        } elseif ($client['send_at'] !== null && $now >= $client['send_at']) {
            $write[] = $client['socket'];
        }
    }

    $changed = @stream_select($read, $write, $except, 0, 5_000);
    if ($changed === false) {
        break;
    }

    if (in_array($server, $read, true)) {
        $conn = @stream_socket_accept($server, 0);
        if (is_resource($conn)) {
            stream_set_blocking($conn, false);
            $clients[(int) $conn] = [
                'socket' => $conn,
                'buffer' => '',
                'parsed' => false,
                'send_at' => null,
                'response' => '',
            ];
        }
    }

    foreach ($read as $sock) {
        if ($sock === $server) {
            continue;
        }
        $id = (int) $sock;
        if (! isset($clients[$id])) {
            continue;
        }

        $chunk = @fread($sock, 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($sock)) {
                @fclose($sock);
                unset($clients[$id]);
            }
            continue;
        }

        $clients[$id]['buffer'] .= $chunk;
        $headerEnd = strpos($clients[$id]['buffer'], "\r\n\r\n");
        if ($headerEnd === false) {
            continue;
        }

        $headerBlock = substr($clients[$id]['buffer'], 0, $headerEnd);
        $bodyPart = substr($clients[$id]['buffer'], $headerEnd + 4);
        $lines = explode("\r\n", $headerBlock);
        $requestLine = $lines[0] ?? 'GET / HTTP/1.1';
        $parts = explode(' ', $requestLine);
        $method = strtoupper($parts[0] ?? 'GET');
        $path = $parts[1] ?? '/';

        $headers = [];
        $contentLength = 0;
        for ($i = 1; $i < count($lines); $i++) {
            if (! str_contains($lines[$i], ':')) {
                continue;
            }
            [$name, $value] = explode(':', $lines[$i], 2);
            $lower = strtolower(trim($name));
            $headers[$lower] = trim($value);
            if ($lower === 'content-length') {
                $contentLength = (int) trim($value);
            }
        }

        if (strlen($bodyPart) < $contentLength) {
            continue;
        }

        $body = substr($bodyPart, 0, $contentLength);
        [$delayMs, $status, $statusText, $respHeaders, $respBody] = buildResponse($method, $path, $headers, $body);

        $rawResponse = sprintf("HTTP/1.1 %d %s\r\n", $status, $statusText);
        foreach ($respHeaders as $hName => $hVal) {
            $rawResponse .= "{$hName}: {$hVal}\r\n";
        }
        $rawResponse .= 'Content-Length: '.strlen($respBody)."\r\n";
        $rawResponse .= "Connection: close\r\n\r\n";
        $rawResponse .= $respBody;

        $clients[$id]['parsed'] = true;
        $clients[$id]['send_at'] = microtime(true) + ($delayMs / 1000.0);
        $clients[$id]['response'] = $rawResponse;
    }

    $now = microtime(true);
    foreach ($clients as $id => $client) {
        if (! $client['parsed'] || $client['send_at'] === null || $now < $client['send_at']) {
            continue;
        }

        $written = @fwrite($client['socket'], $client['response']);
        if ($written === false) {
            @fclose($client['socket']);
            unset($clients[$id]);
            continue;
        }

        if ($written >= strlen($client['response'])) {
            @fclose($client['socket']);
            unset($clients[$id]);
        } else {
            $clients[$id]['response'] = substr($client['response'], $written);
        }
    }
}

/**
 * @param  array<string, string>  $headers
 * @return array{0: int, 1: int, 2: string, 3: array<string, string>, 4: string}
 */
function buildResponse(string $method, string $path, array $headers, string $body): array
{
    if (preg_match('#^/delay/(\d+)/([a-zA-Z0-9_-]+)$#', $path, $m) === 1) {
        $delayMs = (int) $m[1];
        $itemId = $m[2];
        $payload = json_encode([
            'id' => $itemId,
            'delay_ms' => $delayMs,
            'method' => $method,
            'x_client_header' => $headers['x-client-header'] ?? null,
        ], JSON_THROW_ON_ERROR);

        return [$delayMs, 200, 'OK', ['Content-Type' => 'application/json', 'X-Item-Id' => $itemId], $payload];
    }

    if ($path === '/echo') {
        $payload = json_encode([
            'method' => $method,
            'content_type' => $headers['content-type'] ?? null,
            'body' => $body,
        ], JSON_THROW_ON_ERROR);

        return [0, 201, 'Created', ['Content-Type' => 'application/json'], $payload];
    }

    if (preg_match('#^/status/(\d{3})$#', $path, $m) === 1) {
        $code = (int) $m[1];
        $payload = json_encode(['status' => $code], JSON_THROW_ON_ERROR);

        return [0, $code, $code === 404 ? 'Not Found' : 'Status', ['Content-Type' => 'application/json'], $payload];
    }

    $payload = json_encode(['error' => 'not found', 'path' => $path], JSON_THROW_ON_ERROR);

    return [0, 404, 'Not Found', ['Content-Type' => 'application/json'], $payload];
}
