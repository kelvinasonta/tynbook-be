<?php

use Illuminate\Support\Facades\Route;
use Modules\Auth\Http\Controllers\AccountDeletionController;
use Modules\Auth\Http\Controllers\EmailVerificationController;
use Modules\Auth\Http\Controllers\LoginController;
use Modules\Auth\Http\Controllers\LogoutController;
use Modules\Auth\Http\Controllers\MeController;
use Modules\Auth\Http\Controllers\PasswordResetController;
use Modules\Auth\Http\Controllers\RegisterController;
use Modules\Auth\Http\Controllers\SessionController;
use Modules\Auth\Http\Controllers\SocialAuthController;
use Modules\Auth\Http\Controllers\TwoFactorController;
use Modules\Auth\Http\Controllers\UpdateAccountController;
use Modules\Auth\Http\Controllers\UpdateBusinessController;
use Modules\Auth\Http\Controllers\UpdatePasswordController;

// Public Auth (rate-limited)
Route::post('/auth/register', RegisterController::class)
    ->middleware('throttle:auth-register');
Route::post('/auth/forgot-password', [PasswordResetController::class, 'forgot'])
    ->middleware('throttle:password-reset');
Route::post('/auth/email/resend', [EmailVerificationController::class, 'resend'])
    ->middleware('throttle:auth-email-resend');

Route::middleware('throttle:15,1')->group(function (): void {
    Route::post('/auth/login', LoginController::class);
    Route::post('/auth/2fa/challenge', [TwoFactorController::class, 'challenge']);
    Route::post('/auth/reset-password', [PasswordResetController::class, 'reset']);
    Route::get('/auth/email/status', [EmailVerificationController::class, 'status']);
    Route::post('/auth/email/verify', [EmailVerificationController::class, 'verify']);
    Route::get('/auth/oauth/providers', [SocialAuthController::class, 'providers']);
    Route::get('/auth/oauth/{provider}/redirect', [SocialAuthController::class, 'redirect']);
    Route::get('/auth/oauth/{provider}/callback', [SocialAuthController::class, 'callback']);
    Route::post('/auth/oauth/exchange', [SocialAuthController::class, 'exchange']);
});

// Protected Auth (verified users only)
Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::get('/auth/me', MeController::class);
    Route::put('/auth/account', UpdateAccountController::class);
    Route::get('/auth/sessions', [SessionController::class, 'index']);
    Route::get('/auth/login-attempts', [SessionController::class, 'loginAttempts']);
    Route::delete('/auth/sessions', [SessionController::class, 'destroyOthers']);
    Route::delete('/auth/sessions/{tokenId}', [SessionController::class, 'destroy']);
    Route::put('/auth/business', UpdateBusinessController::class);

    Route::middleware('throttle:password-change')->group(function (): void {
        Route::delete('/auth/account', AccountDeletionController::class);
        Route::post('/auth/2fa/setup', [TwoFactorController::class, 'setup']);
        Route::post('/auth/2fa/confirm', [TwoFactorController::class, 'confirm']);
        Route::post('/auth/2fa/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes']);
        Route::delete('/auth/2fa', [TwoFactorController::class, 'disable']);
        Route::delete('/auth/oauth', [SocialAuthController::class, 'unlink']);
        Route::put('/auth/password', UpdatePasswordController::class);
    });
});

// Logout remains accessible even before email verification
Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', LogoutController::class);
});
