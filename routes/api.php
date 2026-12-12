<?php

use App\Http\Controllers\Admin\AdminCompanyController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminPlatformController;
use Illuminate\Support\Facades\Route;
use Modules\Documents\Http\Controllers\PublicCmsController;
use Modules\Shared\Http\Controllers\HealthCheckController;
use Modules\Workspace\Http\Controllers\DashboardSummaryController;

// Public Uptime & Readiness Health Probe (checks DB + Cache without exposing internals)
Route::get('/health', HealthCheckController::class)->middleware('throttle:60,1');

// Public CMS Pages (module-specific public routes live under Modules/*/routes/api.php)
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/public/cms', [PublicCmsController::class, 'pages']);
    Route::get('/public/cms/{slug}', [PublicCmsController::class, 'showPage']);
});

// Core Protected Tenant Summary (all domain APIs live under Modules/*/routes/api.php)
Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::get('/dashboard', DashboardSummaryController::class);
});

// Super Admin Control Panel API
Route::prefix('admin')
    ->middleware(['auth:sanctum', 'verified_api', 'super_admin'])
    ->group(function (): void {
        Route::get('/analytics', [AdminDashboardController::class, 'analytics']);
        Route::get('/audit-logs', [AdminDashboardController::class, 'auditLogs']);
        Route::get('/health', [AdminDashboardController::class, 'systemHealth']);
        Route::post('/failed-jobs/{id}/retry', [AdminDashboardController::class, 'retryFailedJob']);
        Route::post('/failed-jobs/flush', [AdminDashboardController::class, 'flushFailedJobs']);

        Route::get('/companies', [AdminCompanyController::class, 'index']);
        Route::post('/companies', [AdminCompanyController::class, 'store']);
        Route::get('/companies/{business}', [AdminCompanyController::class, 'show']);
        Route::patch('/companies/{business}/status', [AdminCompanyController::class, 'updateStatus']);
        Route::patch('/companies/{business}/subscription', [AdminCompanyController::class, 'updateSubscriptionAndModules']);
        Route::post('/companies/{business}/backup', [AdminCompanyController::class, 'triggerBackup']);
        Route::post('/companies/{business}/migrate', [AdminCompanyController::class, 'triggerMigrate']);
        Route::delete('/companies/{business}', [AdminCompanyController::class, 'destroy']);

        Route::get('/plans', [AdminPlatformController::class, 'listPlans']);
        Route::put('/plans/{planKey}', [AdminPlatformController::class, 'upsertPlan']);
        Route::get('/users', [AdminPlatformController::class, 'listUsers']);
        Route::patch('/users/{user}', [AdminPlatformController::class, 'updateUser']);
        Route::get('/transactions', [AdminPlatformController::class, 'transactions']);
        Route::get('/cms-pages', [AdminPlatformController::class, 'listCmsPages']);
        Route::put('/cms-pages/{slug}', [AdminPlatformController::class, 'upsertCmsPage']);
        Route::delete('/cms-pages/{page}', [AdminPlatformController::class, 'deleteCmsPage']);
        Route::get('/announcements', [AdminPlatformController::class, 'listAnnouncements']);
        Route::post('/announcements', [AdminPlatformController::class, 'storeAnnouncement']);
        Route::post('/announcements/{announcement}/toggle', [AdminPlatformController::class, 'toggleAnnouncement']);
        Route::delete('/announcements/{announcement}', [AdminPlatformController::class, 'deleteAnnouncement']);
        Route::get('/templates', [AdminPlatformController::class, 'listTemplates']);
        Route::put('/templates/{slug}', [AdminPlatformController::class, 'upsertTemplate']);
        Route::get('/settings', [AdminPlatformController::class, 'settings']);
        Route::put('/settings', [AdminPlatformController::class, 'updateSettings']);
        Route::post('/maintenance', [AdminPlatformController::class, 'toggleMaintenance']);
        Route::get('/support-tickets', [AdminPlatformController::class, 'listTickets']);
        Route::get('/support-tickets/{ticket}', [AdminPlatformController::class, 'showTicket']);
        Route::post('/support-tickets/{ticket}/reply', [AdminPlatformController::class, 'replyTicket']);
        Route::patch('/support-tickets/{ticket}/status', [AdminPlatformController::class, 'updateTicketStatus']);
    });
