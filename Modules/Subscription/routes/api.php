<?php

use Illuminate\Support\Facades\Route;
use Modules\Subscription\Http\Controllers\BillingController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::get('/billing', [BillingController::class, 'index']);
    Route::post('/billing/checkout', [BillingController::class, 'checkout']);
    Route::post('/billing/verify', [BillingController::class, 'verify']);
    Route::post('/billing/subscribe', [BillingController::class, 'subscribe']);
    Route::post('/billing/cancel', [BillingController::class, 'cancel']);
    Route::post('/billing/downgrade', [BillingController::class, 'downgrade']);
    Route::get('/audit-logs', [BillingController::class, 'auditLogs']);
});
