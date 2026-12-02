<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Examples\LaravelHttp\Data\HttpBatchRequest;

final class AggregationController
{
    public function fetch(Request $request, ConcurrentHttpClient $http): JsonResponse
    {
        /** @var list<array{key: string, url: string, method?: string}> $rawTargets */
        $rawTargets = $request->input('targets', []);

        $requests = [];
        foreach ($rawTargets as $target) {
            $requests[] = new HttpBatchRequest(
                key: (string) $target['key'],
                url: (string) $target['url'],
                method: (string) ($target['method'] ?? 'GET'),
            );
        }

        $result = $http->sendBatch($requests);

        $items = [];
        foreach ($result->responses as $key => $response) {
            $items[$key] = [
                'ok' => $response->ok,
                'status' => $response->status,
                'body' => $response->body,
                'error_kind' => $response->errorKind,
                'duration_ms' => $response->durationMs,
            ];
        }

        return response()->json([
            'crate' => $result->crateName,
            'crate_version' => $result->crateVersion,
            'total_duration_ms' => $result->totalDurationMs,
            'responses' => $items,
        ]);
    }
}
