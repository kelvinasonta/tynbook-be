<?php

use App\Http\Controllers\Admin\AdminBrandAssetController;
use App\Http\Controllers\Admin\AdminCompanyController;
use App\Http\Controllers\Admin\AdminContactController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminMailboxController;
use App\Http\Controllers\Admin\AdminPlatformController;
use App\Http\Controllers\Admin\AdminSeoController;
use App\Http\Controllers\Admin\AdminTeamMemberController;
use App\Http\Controllers\PublicContactController;
use App\Http\Controllers\PublicSeoController;
use App\Http\Controllers\PublicTeamController;
use Illuminate\Support\Facades\Route;
use Modules\Documents\Http\Controllers\PublicCmsController;
use Modules\Shared\Http\Controllers\HealthCheckController;
use Modules\Subscription\Http\Controllers\PublicPlanController;
use Modules\Workspace\Http\Controllers\DashboardSummaryController;

// Public Uptime & Readiness Health Probe (checks DB + Cache without exposing internals)
Route::get('/health', HealthCheckController::class)->middleware('throttle:60,1');

// Public CMS, Plans & SEO Metadata Endpoints
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/public/cms', [PublicCmsController::class, 'pages']);
    Route::get('/public/cms/{slug}', [PublicCmsController::class, 'showPage']);
    Route::get('/public/team', [PublicTeamController::class, 'index']);
    Route::get('/public/team/photos/{filename}', [PublicTeamController::class, 'photo']);
    Route::get('/public/plans', [PublicPlanController::class, 'index']);
    Route::get('/public/brand/assets/{asset}', [AdminBrandAssetController::class, 'showPublic']);
    Route::get('/public/seo/manifest', [PublicSeoController::class, 'manifest']);
    Route::get('/public/seo/resolve', [PublicSeoController::class, 'resolve']);
});

// Public Contact Submission Endpoint (strict anti-spam rate limit)
Route::post('/public/contact', [PublicContactController::class, 'store'])
    ->middleware('throttle:5,10');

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
        Route::post('/brand/assets/{asset}', [AdminBrandAssetController::class, 'upload']);
        Route::delete('/brand/assets/{asset}', [AdminBrandAssetController::class, 'destroy']);
        Route::post('/maintenance', [AdminPlatformController::class, 'toggleMaintenance']);
        Route::get('/support-tickets', [AdminPlatformController::class, 'listTickets']);
        Route::get('/support-tickets/{ticket}', [AdminPlatformController::class, 'showTicket']);
        Route::post('/support-tickets/{ticket}/reply', [AdminPlatformController::class, 'replyTicket']);
        Route::patch('/support-tickets/{ticket}/status', [AdminPlatformController::class, 'updateTicketStatus']);

        Route::get('/mailbox/accounts', [AdminMailboxController::class, 'accounts']);
        Route::post('/mailbox/accounts', [AdminMailboxController::class, 'storeAccount']);
        Route::put('/mailbox/accounts/{accountId}', [AdminMailboxController::class, 'updateAccount']);
        Route::delete('/mailbox/accounts/{accountId}', [AdminMailboxController::class, 'destroyAccount']);
        Route::post('/mailbox/accounts/{accountId}/test', [AdminMailboxController::class, 'testConnection']);
        Route::get('/mailbox/settings', [AdminMailboxController::class, 'settings']);
        Route::put('/mailbox/settings', [AdminMailboxController::class, 'updateSettings']);
        Route::post('/mailbox/test', [AdminMailboxController::class, 'testConnection']);
        Route::get('/mailbox/messages', [AdminMailboxController::class, 'messages']);
        Route::get('/mailbox/messages/{uid}', [AdminMailboxController::class, 'showMessage']);
        Route::delete('/mailbox/messages/{uid}', [AdminMailboxController::class, 'deleteMessage']);
        Route::post('/mailbox/send', [AdminMailboxController::class, 'send']);

        Route::get('/seo-pages', [AdminSeoController::class, 'index']);
        Route::post('/seo-pages', [AdminSeoController::class, 'store']);
        Route::put('/seo-pages/{seoPage}', [AdminSeoController::class, 'update']);
        Route::delete('/seo-pages/{seoPage}', [AdminSeoController::class, 'destroy']);
        Route::post('/seo-pages/seed-defaults', [AdminSeoController::class, 'seedDefaults']);

        Route::get('/team-members', [AdminTeamMemberController::class, 'index']);
        Route::post('/team-members', [AdminTeamMemberController::class, 'store']);
        Route::put('/team-members/{teamMember}', [AdminTeamMemberController::class, 'update']);
        Route::post('/team-members/{teamMember}/photo', [AdminTeamMemberController::class, 'uploadPhoto']);
        Route::delete('/team-members/{teamMember}', [AdminTeamMemberController::class, 'destroy']);
        Route::post('/team-members/seed-defaults', [AdminTeamMemberController::class, 'seedDefaults']);

        Route::get('/contact-messages', [AdminContactController::class, 'index']);
        Route::get('/contact-messages/{contactSubmission}', [AdminContactController::class, 'show']);
        Route::patch('/contact-messages/{contactSubmission}', [AdminContactController::class, 'update']);
        Route::post('/contact-messages/{contactSubmission}/reply', [AdminContactController::class, 'reply']);
        Route::delete('/contact-messages/{contactSubmission}', [AdminContactController::class, 'destroy']);
    });
