<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Modules\Shared\Services\FeatureFlagService;

Route::get('/features', function (FeatureFlagService $features): JsonResponse {
    return response()->json([
        'features' => $features->all(),
    ]);
});
