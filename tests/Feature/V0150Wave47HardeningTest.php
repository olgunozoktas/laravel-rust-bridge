<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\ImageVariants\Exceptions\InvalidImageInputException;
use Olgun\RustBridge\Examples\ImageVariants\Support\ImageInputValidator;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelRustHttpClient;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

// ---------------------------------------------------------------------------
// 1. SidecarTransport bounded chunked fgets() frame reads
// ---------------------------------------------------------------------------

it('Wave47: SidecarTransport bounds fgets reads to maxResponseBytes + 1 and rejects oversized unterminated responses immediately without stalling', function (): void {
    expect(SidecarTransport::effectiveReadChunkSize(513, 65_536))->toBe(513)
        ->and(SidecarTransport::effectiveReadChunkSize(100_000, 65_536))->toBe(65_536)
        ->and(SidecarTransport::effectiveReadChunkSize(1, 65_536))->toBe(1);

    // Server sends 513 bytes without a newline and then sleeps for 5s.
    // With bounded fgets($stream, 514), SidecarTransport(maxResponseBytes: 512) MUST abort immediately
    // on byte 513 instead of waiting for 65,536 bytes or the 4s read timeout.
    $server = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($server, false) . "\n";
        flush();
        $client = @stream_socket_accept($server, 5.0);
        if ($client) {
            stream_set_timeout($client, 2);
            fgets($client);
            fwrite($client, str_repeat('A', 513));
            fflush($client);
            usleep(4_000_000);
            fclose($client);
        }
        fclose($server);
        PHP,
    ]);

    try {
        $transport = new SidecarTransport(
            endpoint: $server->readyEndpoint,
            connectTimeoutSeconds: 2.0,
            readTimeoutSeconds: 4.0,
            persistent: true,
            maxResponseBytes: 512,
        );

        $started = hrtime(true);
        $caught = null;
        try {
            $transport->call('echo', 'oversized');
        } catch (SidecarTransportException $exception) {
            $caught = $exception;
        }
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        expect($caught)->toBeInstanceOf(SidecarTransportException::class)
            ->and($caught->getMessage())->toContain('exceeds the 512 byte limit')
            ->and($elapsedMs)->toBeLessThan(2000.0);
    } finally {
        $server->stop();
    }
});

it('Wave47: SidecarTransport reads multi-chunk valid responses cleanly and enforces limits across chunk boundaries', function (): void {
    $server = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        '-r',
        <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo "READY tcp://" . stream_socket_get_name($server, false) . "\n";
        flush();
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_accept($server, 0.2);
            if (! $client) {
                continue;
            }
            stream_set_timeout($client, 2);
            while (($line = fgets($client)) !== false) {
                $req = json_decode($line, true);
                if (! is_array($req)) {
                    break;
                }
                $size = (int) ($req['payload']['size'] ?? 10);
                fwrite($client, json_encode([
                    'id' => $req['id'],
                    'ok' => true,
                    'result' => ['blob' => str_repeat('x', $size)],
                ])."\n");
                fflush($client);
            }
            fclose($client);
        }
        fclose($server);
        PHP,
    ]);

    try {
        // Multi-chunk (~72 KiB) reply within 128 KiB limit succeeds.
        $okTransport = new SidecarTransport(
            endpoint: $server->readyEndpoint,
            readTimeoutSeconds: 3.0,
            maxResponseBytes: 131_072,
        );
        $reply = $okTransport->call('blob', 'get', ['size' => 72_000]);
        expect(strlen((string) $reply['blob']))->toBe(72_000);
        $okTransport->disconnect();

        // Multi-chunk reply exceeding 66,000 byte limit fails on the second chunk boundary.
        $cappedTransport = new SidecarTransport(
            endpoint: $server->readyEndpoint,
            readTimeoutSeconds: 3.0,
            maxResponseBytes: 66_000,
        );
        expect(fn () => $cappedTransport->call('blob', 'get', ['size' => 72_000]))
            ->toThrow(SidecarTransportException::class, 'exceeds the 66000 byte limit');
    } finally {
        $server->stop();
    }
});

// ---------------------------------------------------------------------------
// 2. LaravelRustHttpClient CR/LF/NUL & duplicate/conflicting Content-Type preflight
// ---------------------------------------------------------------------------

it('Wave47: LaravelRustHttpClient enforces strict CR/LF/NUL preflight on URL, method, contentType, headers, and duplicate/conflicting Content-Type', function (): void {
    $transport = new RecordingTransport;
    $client = new LaravelRustHttpClient($transport);

    $forgeRequest = static function (array $props): HttpBatchRequest {
        $ref = new ReflectionClass(HttpBatchRequest::class);
        /** @var HttpBatchRequest $obj */
        $obj = $ref->newInstanceWithoutConstructor();
        $defaults = [
            'key' => 'req',
            'url' => 'https://example.com/v1',
            'method' => 'GET',
            'headers' => [],
            'body' => null,
            'contentType' => null,
            'timeoutMs' => null,
        ];
        foreach (array_merge($defaults, $props) as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($obj, $value);
        }

        return $obj;
    };

    $invalidCases = [
        'url crlf' => $forgeRequest(['url' => "https://example.com/a\r\nX-Injected: 1"]),
        'url lf' => $forgeRequest(['url' => "https://example.com/a\nbar"]),
        'url nul' => $forgeRequest(['url' => "https://example.com/a\0b"]),
        'method crlf' => $forgeRequest(['method' => "GET\r\n"]),
        'method nul' => $forgeRequest(['method' => "POST\0"]),
        'method blank' => $forgeRequest(['method' => '   ']),
        'contentType crlf' => $forgeRequest(['contentType' => "application/json\r\nX-Bad: 1"]),
        'contentType nul' => $forgeRequest(['contentType' => "text/plain\0"]),
        'header name crlf' => $forgeRequest(['headers' => ["X-A\r\nX-B" => 'ok']]),
        'header name blank' => $forgeRequest(['headers' => ['   ' => 'ok']]),
        'header value nul' => $forgeRequest(['headers' => ['X-Test' => "ok\0bad"]]),
        'duplicate Content-Type keys' => $forgeRequest([
            'headers' => [
                'Content-Type' => 'text/plain',
                'content-type' => 'application/json',
            ],
        ]),
        'conflicting contentType and header' => $forgeRequest([
            'method' => 'POST',
            'body' => '{}',
            'contentType' => 'application/json',
            'headers' => ['Content-Type' => 'text/plain'],
        ]),
    ];

    foreach ($invalidCases as $label => $badRequest) {
        expect(fn () => $client->sendBatch([$badRequest]))
            ->toThrow(InvalidArgumentException::class, null, "case {$label} must be rejected");
    }

    expect($transport->calls)->toBe([]);
});

// ---------------------------------------------------------------------------
// 3. HttpBatchResponse multi-value response headers & sensitive redaction
// ---------------------------------------------------------------------------

it('Wave47: HttpBatchResponse preserves multi-value headers and redacts sensitive multi-value headers in __debugInfo()', function (): void {
    $response = HttpBatchResponse::fromPayload([
        'key' => 'multi',
        'ok' => true,
        'status' => 200,
        'url' => 'https://alice:SECRET_URL_PW@example.com/login',
        'headers' => [
            'content-type' => 'application/json',
            'set-cookie' => "sid=secret_cookie_1; Path=/\ncsrf=secret_cookie_2; Path=/",
            'vary' => 'Accept-Encoding, Origin',
            'link' => '<https://example.com/p2>; rel="next", <https://example.com/p1>; rel="prev"',
        ],
        'header_values' => [
            'set-cookie' => ['sid=secret_cookie_1; Path=/', 'csrf=secret_cookie_2; Path=/'],
            'vary' => ['Accept-Encoding', 'Origin'],
            'link' => ['<https://example.com/p2>; rel="next"', '<https://example.com/p1>; rel="prev"'],
        ],
        'body' => '{"ok":true}',
        'duration_ms' => 4.2,
    ]);

    expect($response->headerValues('Set-Cookie'))
        ->toBe(['sid=secret_cookie_1; Path=/', 'csrf=secret_cookie_2; Path=/'])
        ->and($response->headerValues('vary'))->toBe(['Accept-Encoding', 'Origin'])
        ->and($response->headerValues('LINK'))->toHaveCount(2)
        ->and($response->headerValues('Content-Type'))->toBe(['application/json'])
        ->and($response->headerValues('X-Missing'))->toBe([]);

    $debug = $response->__debugInfo();
    $rendered = json_encode($debug, JSON_THROW_ON_ERROR);

    expect($rendered)->not->toContain('SECRET_URL_PW')
        ->and($rendered)->not->toContain('secret_cookie_1')
        ->and($rendered)->not->toContain('secret_cookie_2')
        ->and($debug['headers']['set-cookie'])->toBe('[REDACTED]')
        ->and($debug['headerValues']['set-cookie'])->toBe(['[REDACTED]', '[REDACTED]'])
        ->and($debug['headerValues']['vary'])->toBe(['Accept-Encoding', 'Origin']);
});

// ---------------------------------------------------------------------------
// 4. ImageInputValidator hard max_input_bytes cap & pre-decode enforcement
// ---------------------------------------------------------------------------

it('Wave47: ImageInputValidator clamps maxInputBytes to MAX_ALLOWED_INPUT_BYTES and enforces it before header decoding', function (): void {
    $clamped = new ImageInputValidator(maxInputBytes: PHP_INT_MAX);
    expect($clamped->maxInputBytes)->toBe(ImageInputValidator::MAX_ALLOWED_INPUT_BYTES);

    $strict = new ImageInputValidator(maxInputBytes: 64);
    $oversizedGarbage = str_repeat('Z', 65);

    expect(fn () => $strict->validateImageHeader($oversizedGarbage))
        ->toThrow(InvalidImageInputException::class, 'exceeds maximum allowed limit (64 bytes)')
        ->and(fn () => $strict->validateImageHeader(''))
        ->toThrow(InvalidImageInputException::class, 'Input image bytes cannot be empty.');

    if (extension_loaded('laravel_rust_image_variants') && function_exists('laravel_rust_image_variants_generate_webp_variants')) {
        // Native FFI enforces explicit max_input_bytes cap deterministically BEFORE decoding corrupt bytes.
        expect(fn () => laravel_rust_image_variants_generate_webp_variants(
            $oversizedGarbage,
            [32],
            80,
            4,
            ['max_input_bytes' => 64],
        ))->toThrow(Exception::class, 'INVALID_INPUT: image security limit exceeded: input size 65 bytes exceeds maximum 64 bytes');
    }
});
