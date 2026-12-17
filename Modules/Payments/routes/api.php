<?php

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\BachsWebhookController;
use Modules\Payments\Http\Controllers\BankTransferMatchController;
use Modules\Payments\Http\Controllers\FlutterwaveWebhookController;
use Modules\Payments\Http\Controllers\PaymentController;
use Modules\Payments\Http\Controllers\PaystackWebhookController;

Route::middleware('throttle:60,1')->group(function (): void {
    Route::post('/webhooks/paystack', [PaystackWebhookController::class, 'handle']);
    Route::post('/webhooks/bachs', [BachsWebhookController::class, 'handle']);
    Route::post('/webhooks/flutterwave', [FlutterwaveWebhookController::class, 'handle']);
});

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::post('/invoices/{invoice}/payments', [PaymentController::class, 'store']);
    Route::get('/payments', [PaymentController::class, 'index']);
    Route::post('/payments/auto-match/parse', [BankTransferMatchController::class, 'parse']);
    Route::post('/payments/auto-match/apply', [BankTransferMatchController::class, 'apply']);
    Route::post('/payments/{payment}/verify', [PaymentController::class, 'verify']);
    Route::get('/payments/{payment}/receipt/pdf', [PaymentController::class, 'receiptPdf']);
});
