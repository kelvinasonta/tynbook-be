<?php

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\EmailSystemController;
use Modules\Notifications\Http\Controllers\NotificationController;
use Modules\Notifications\Http\Controllers\StaffWhatsAppLinkController;
use Modules\Notifications\Http\Controllers\WhatsAppIntegrationController;
use Modules\Notifications\Http\Controllers\WhatsAppWebhookController;
use Modules\Notifications\Http\Middleware\VerifyMetaSignature;

// Public Meta WhatsApp Cloud API Webhook Ingress
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->middleware('throttle:120,1');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
    ->middleware([VerifyMetaSignature::class, 'throttle:600,1']);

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

    // WhatsApp Integration Diagnostics & Staff Phone Linking
    Route::post('/integrations/whatsapp/test', [WhatsAppIntegrationController::class, 'sendTest'])->middleware('throttle:15,1');
    Route::post('/account/whatsapp/request-otp', [StaffWhatsAppLinkController::class, 'requestOtp'])->middleware('throttle:5,15');
    Route::post('/account/whatsapp/verify-otp', [StaffWhatsAppLinkController::class, 'verifyOtp'])->middleware('throttle:10,15');
    Route::delete('/account/whatsapp', [StaffWhatsAppLinkController::class, 'unlink'])->middleware('throttle:15,1');
});
