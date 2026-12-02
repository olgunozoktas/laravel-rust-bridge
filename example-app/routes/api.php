<?php

declare(strict_types=1);

use App\Http\Controllers\AggregationController;
use App\Http\Controllers\ScreenshotController;
use Illuminate\Support\Facades\Route;

Route::post('/screenshots/variants', [ScreenshotController::class, 'variants']);
Route::post('/aggregate', [AggregationController::class, 'fetch']);
