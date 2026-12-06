<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResponse;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchResult;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelRustHttpClient;
use Olgun\RustBridge\Tests\Support\RecordingTransport;

it('refuses an HTTP batch request with an empty key, an empty URL or a timeout under 1 ms', function (): void {
    expect(fn () => new HttpBatchRequest(' ', 'https://example.com'))
        ->toThrow(InvalidArgumentException::class, 'HttpBatchRequest key cannot be empty.')
        ->and(fn () => new HttpBatchRequest('users', ''))
        ->toThrow(InvalidArgumentException::class, 'HttpBatchRequest "users" URL cannot be empty.')
        ->and(fn () => HttpBatchRequest::get('users', 'https://example.com', timeoutMs: 0))
        ->toThrow(InvalidArgumentException::class, 'HttpBatchRequest "users" timeoutMs must be positive.')
        ->and(fn () => HttpBatchRequest::get('users', 'https://example.com', timeoutMs: -5))
        ->toThrow(InvalidArgumentException::class, 'timeoutMs must be positive.');
});

it('serializes a GET request with an upper-case method, headers as an object and no optional fields', function (): void {
    $payload = (new HttpBatchRequest('users', 'https://example.com/u', method: 'get'))->toPayload();

    expect($payload['method'])->toBe('GET')
        ->and($payload['headers'])->toEqual((object) [])
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->toContain('"headers":{}')
        ->and($payload)->not->toHaveKeys(['body', 'content_type', 'timeout_ms']);

    $get = HttpBatchRequest::get('users', 'https://example.com/u', ['Accept' => 'application/json'], 250)->toPayload();
    expect($get)->toBe([
        'key' => 'users',
        'method' => 'GET',
        'url' => 'https://example.com/u',
        'headers' => ['Accept' => 'application/json'],
        'timeout_ms' => 250,
    ]);
});

it('builds a JSON POST request with its body and content type', function (): void {
    $request = HttpBatchRequest::postJson('create', 'https://example.com/u', ['name' => 'Ada', 'tags' => [1, 2]]);

    expect($request->method)->toBe('POST')
        ->and($request->contentType)->toBe('application/json')
        ->and($request->toPayload()['body'])->toBe('{"name":"Ada","tags":[1,2]}')
        ->and($request->toPayload()['content_type'])->toBe('application/json');

    expect(fn () => HttpBatchRequest::postJson('bad', 'https://example.com', ['x' => NAN]))
        ->toThrow(JsonException::class);
});

it('reads a response payload and keeps only string header names with scalar values', function (): void {
    $response = HttpBatchResponse::fromPayload([
        'key' => 'users',
        'ok' => true,
        'status' => '200',
        'url' => 'https://example.com/u',
        'headers' => ['content-type' => 'application/json', 'x-count' => 3, 0 => 'numeric-name', 'x-list' => ['a']],
        'body' => '{"id":7}',
        'duration_ms' => '12.5',
    ]);

    expect($response->status)->toBe(200)
        ->and($response->headers)->toBe(['content-type' => 'application/json', 'x-count' => '3'])
        ->and($response->durationMs)->toBe(12.5)
        ->and($response->json())->toBe(['id' => 7])
        ->and($response->errorKind)->toBeNull();

    $empty = HttpBatchResponse::fromPayload(['headers' => 'not-an-array']);
    expect($empty->key)->toBe('')
        ->and($empty->ok)->toBeFalse()
        ->and($empty->status)->toBeNull()
        ->and($empty->headers)->toBe([])
        ->and($empty->body)->toBeNull()
        ->and($empty->json())->toBeNull()
        ->and($empty->durationMs)->toBe(0.0);

    $error = HttpBatchResponse::fromPayload(['key' => 'k', 'error_kind' => 'blocked', 'error_message' => 'private network']);
    expect($error->errorKind)->toBe('blocked')
        ->and($error->errorMessage)->toBe('private network');

    expect(fn () => HttpBatchResponse::fromPayload(['body' => '{oops'])->json())->toThrow(JsonException::class);
});

it('calls a response successful only for ok replies with a 2xx status', function (bool $ok, ?int $status, bool $expected): void {
    $response = HttpBatchResponse::fromPayload(['key' => 'k', 'ok' => $ok, 'status' => $status]);

    expect($response->successful())->toBe($expected);
})->with([
    '200' => [true, 200, true],
    '299' => [true, 299, true],
    '199' => [true, 199, false],
    '300' => [true, 300, false],
    '500' => [true, 500, false],
    'no status' => [true, null, false],
    'not ok' => [false, 200, false],
]);

it('finds a response by key and is all successful only when each response is', function (): void {
    $ok = HttpBatchResponse::fromPayload(['key' => 'a', 'ok' => true, 'status' => 204]);
    $failed = HttpBatchResponse::fromPayload(['key' => 'b', 'ok' => true, 'status' => 404]);

    expect((new HttpBatchResult([], 0.0, 'laravel-rust', '0.1.4'))->allSuccessful())->toBeTrue()
        ->and((new HttpBatchResult(['a' => $ok], 1.0, 'laravel-rust', '0.1.4'))->allSuccessful())->toBeTrue()
        ->and((new HttpBatchResult(['a' => $ok, 'b' => $failed], 1.0, 'laravel-rust', '0.1.4'))->allSuccessful())->toBeFalse()
        ->and((new HttpBatchResult(['a' => $ok], 1.0, 'laravel-rust', '0.1.4'))->get('a'))->toBe($ok)
        ->and((new HttpBatchResult(['a' => $ok], 1.0, 'laravel-rust', '0.1.4'))->get('missing'))->toBeNull();
});

it('refuses an empty batch, a batch over 1024 requests, a foreign item, a duplicate key and a bad concurrency', function (): void {
    $transport = new RecordingTransport;
    $client = new LaravelRustHttpClient($transport);
    $one = HttpBatchRequest::get('a', 'https://example.com');

    expect(fn () => $client->sendBatch([]))
        ->toThrow(InvalidArgumentException::class, 'At least one HttpBatchRequest is required.')
        ->and(fn () => $client->sendBatch(array_fill(0, 1025, $one)))
        ->toThrow(InvalidArgumentException::class, 'Batch contains 1025 requests, exceeding maximum of 1024.')
        ->and(fn () => $client->sendBatch([$one, 'https://example.com']))
        ->toThrow(InvalidArgumentException::class, 'Every batch item must be an instance of HttpBatchRequest.')
        ->and(fn () => $client->sendBatch([$one, HttpBatchRequest::get('a', 'https://example.org')]))
        ->toThrow(InvalidArgumentException::class, 'Duplicate request key "a" in batch.')
        ->and(fn () => $client->sendBatch([$one], 0))
        ->toThrow(InvalidArgumentException::class, 'Invalid maxConcurrency 0: expected an integer between 1 and 1024.')
        ->and(fn () => $client->sendBatch([$one], 1025))
        ->toThrow(InvalidArgumentException::class, 'Invalid maxConcurrency 1025');

    expect($transport->calls)->toBe([]);
});

it('sends the batch to laravel-http.send_batch and maps the replies by key', function (): void {
    $transport = new RecordingTransport([[
        'responses' => [
            ['key' => 'a', 'ok' => true, 'status' => 200, 'body' => 'hi'],
            'not-an-entry',
            ['key' => 'b', 'ok' => false, 'error_kind' => 'timeout'],
        ],
        'total_duration_ms' => 42.5,
        'crate_name' => 'laravel-rust',
        'crate_version' => '0.1.4',
    ]]);
    $client = new LaravelRustHttpClient($transport, defaultMaxConcurrency: 8);

    $result = $client->sendBatch([
        HttpBatchRequest::get('a', 'https://example.com/a'),
        HttpBatchRequest::get('b', 'HTTPS://example.com/b'),
    ]);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['module'])->toBe('laravel-http')
        ->and($transport->calls[0]['action'])->toBe('send_batch')
        ->and($transport->calls[0]['payload']['max_concurrency'])->toBe(8)
        ->and($transport->calls[0]['payload']['requests'])->toHaveCount(2)
        ->and(array_keys($result->responses))->toBe(['a', 'b'])
        ->and($result->get('a')->body)->toBe('hi')
        ->and($result->get('b')->errorKind)->toBe('timeout')
        ->and($result->totalDurationMs)->toBe(42.5)
        ->and($result->crateVersion)->toBe('0.1.4');
});

it('uses safe defaults when the sidecar reply has no responses or crate fields', function (): void {
    $transport = new RecordingTransport([['responses' => 'nope']]);
    $client = new LaravelRustHttpClient($transport);

    $result = $client->sendBatch([HttpBatchRequest::get('a', 'https://example.com')], 1024);

    expect($result->responses)->toBe([])
        ->and($result->totalDurationMs)->toBe(0.0)
        ->and($result->crateName)->toBe('laravel-rust')
        ->and($result->crateVersion)->toBe('unknown')
        ->and($transport->calls[0]['payload']['max_concurrency'])->toBe(1024);
});

it('asks the sidecar for system.health as an idempotent call', function (): void {
    $transport = new RecordingTransport([['status' => 'ok']]);

    expect((new LaravelRustHttpClient($transport))->health())->toBe(['status' => 'ok'])
        ->and($transport->calls[0])->toBe(['module' => 'system', 'action' => 'health', 'payload' => [], 'idempotent' => true]);
});
