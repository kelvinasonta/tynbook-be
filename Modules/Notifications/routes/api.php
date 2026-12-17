<?php

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\EmailSystemController;
use Modules\Notifications\Http\Controllers\NotificationController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // Email System & Templates
    Route::get('/email/templates', [EmailSystemController::class, 'index']);
    Route::put('/email/templates/{slug}', [EmailSystemController::class, 'upsert']);
    Route::post('/email/templates/{slug}/reset', [EmailSystemController::class, 'reset']);
    Route::post('/email/templates/{slug}/preview', [EmailSystemController::class, 'preview']);
    Route::post('/email/templates/{slug}/test', [EmailSystemController::class, 'sendTest'])->middleware('throttle:15,1');
    Route::post('/email/send', [EmailSystemController::class, 'sendCustom'])->middleware('throttle:15,1');
    Route::get('/email/logs', [EmailSystemController::class, 'logs']);

    // In-App Notifications & Real-Time Pulse
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/test-pulse', [NotificationController::class, 'testPulse'])->middleware('throttle:15,1');
});
