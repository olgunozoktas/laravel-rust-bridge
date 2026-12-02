<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;

final class ScreenshotController
{
    public function variants(Request $request, ImageVariantGenerator $generator): JsonResponse
    {
        $bytes = (string) $request->getContent();
        $batch = $generator->generateWebpVariants($bytes);

        $summary = [];
        foreach ($batch->variants as $width => $variant) {
            $summary[$width] = [
                'width' => $variant->width,
                'height' => $variant->height,
                'size_bytes' => $variant->sizeBytes,
                'mime_type' => $variant->mimeType,
                'is_webp' => str_starts_with($variant->bytes, 'RIFF') && substr($variant->bytes, 8, 4) === 'WEBP',
            ];
        }

        return response()->json([
            'backend' => $batch->backend,
            'extension_version' => $batch->extensionVersion,
            'source_width' => $batch->sourceWidth,
            'source_height' => $batch->sourceHeight,
            'variants' => $summary,
        ]);
    }
}
