<?php

use Illuminate\Support\Facades\Route;
use Modules\Assistant\Http\Controllers\CopilotController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // Unified App & WhatsApp Copilot Channel (Judith Assistant)
    Route::get('/copilot/session', [CopilotController::class, 'show']);
    Route::post('/copilot/message', [CopilotController::class, 'message'])->middleware('throttle:30,1');
    Route::delete('/copilot/session', [CopilotController::class, 'reset']);
});
