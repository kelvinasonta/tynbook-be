<?php

use App\Http\Controllers\Admin\AdminCompanyController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminPlatformController;
use Modules\Inventory\Http\Controllers\CatalogItemController;
use Modules\Documents\Http\Controllers\DocumentTemplateController;
use Modules\Documents\Http\Controllers\DocumentVaultController;
use Modules\Documents\Http\Controllers\PublicCmsController;
use Modules\Documents\Http\Controllers\SupportTicketController;
use Modules\Crm\Http\Controllers\CrmController;
use Modules\Crm\Http\Controllers\SalesOrderController;
use Modules\Workspace\Http\Controllers\DashboardSummaryController;
use Modules\Notifications\Http\Controllers\EmailSystemController;
use Modules\Subscription\Http\Controllers\BillingController;
use Modules\Finance\Http\Controllers\BusinessIntelligenceController;
use Modules\Finance\Http\Controllers\FinanceOsController;
use Modules\Finance\Http\Controllers\TaxReportController;
use Modules\Inventory\Http\Controllers\InventoryController;
use Modules\Workspace\Http\Controllers\ModuleController;
use Modules\Notifications\Http\Controllers\NotificationController;
use Modules\Operations\Http\Controllers\OperationsController;
use Modules\Operations\Http\Controllers\PayrollController;
use Modules\Operations\Http\Controllers\ProjectManagementController;
use Modules\Invoicing\Http\Controllers\ChaserController;
use Modules\Customers\Http\Controllers\CustomerController;
use Modules\Customers\Http\Controllers\CustomerImportOAuthController;
use Modules\Customers\Http\Controllers\DebtorLedgerController;
use Modules\Payments\Http\Controllers\PaymentController;
use Modules\Payments\Http\Controllers\PaystackWebhookController;
use Modules\Invoicing\Http\Controllers\QuoteController;
use Modules\Invoicing\Http\Controllers\ReceiptController;
use Modules\Workspace\Http\Controllers\ApprovalWorkflowController;
use Modules\Workspace\Http\Controllers\AuditLogController;
use Modules\Workspace\Http\Controllers\DataExportController;
use Modules\Workspace\Http\Controllers\DataOwnershipController;
use Modules\Workspace\Http\Controllers\OnboardingController;
use Modules\Workspace\Http\Controllers\OrganizationController;
use Modules\Workspace\Http\Controllers\RoleController;
use Modules\Workspace\Http\Controllers\TeamController;
use Modules\Workspace\Http\Controllers\WorkflowController;
use Illuminate\Support\Facades\Route;

// Public Auth & Customer OAuth callback moved to Modules/Auth & Modules/Customers

// Public CMS (Public org logos & invitations moved to Modules/Workspace/routes/api.php)
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/public/cms', [PublicCmsController::class, 'pages']);
    Route::get('/public/cms/{slug}', [PublicCmsController::class, 'showPage']);
});
// Paystack Webhook moved to Modules/Payments/routes/api.php

// Protected Tenant API
Route::middleware('auth:sanctum')->group(function () {
    // Auth routes moved to Modules/Auth/routes/api.php

    // Organization & Onboarding routes moved to Modules/Workspace/routes/api.php

    Route::get('/dashboard', DashboardSummaryController::class);

    // Customers & Debtors routes moved to Modules/Customers/routes/api.php
    // Customer communications moved to Modules/Invoicing/routes/api.php

    // Recurring Invoices & Retainer Schedules moved to Modules/Invoicing/routes/api.php

    // Products & Services Catalog moved to Modules/Inventory/routes/api.php

    // Quotations & Proforma Invoices moved to Modules/Invoicing/routes/api.php

    // Invoices routes moved to Modules/Invoicing/routes/api.php
    // Payments routes moved to Modules/Payments/routes/api.php

    // Official Branded Receipts & Payment Confirmations
    // Receipts moved to Modules/Invoicing/routes/api.php

    // Nigerian Tax Reporting & E-Invoicing Readiness
    // Tax reports moved to Modules/Finance/routes/api.php

    // Document & Message Template Management
    // Templates routes moved to Modules/Documents/routes/api.php

    // DB-Driven Email System (Templates & Delivery Logs)
    // Email System routes moved to Modules/Notifications/routes/api.php

    // Chasers moved to Modules/Invoicing/routes/api.php

    // Team, Invitations, Roles & Granular Permissions
    // Team, Roles & Modules routes moved to Modules/Workspace/routes/api.php

    // Billing & Subscription routes moved to Modules/Subscription/routes/api.php

    // Business OS Modules & Per-Company Isolated Tenancy Lifecycle
    // Modules & Tenancy routes moved to Modules/Workspace/routes/api.php

    // Real-Time In-App Notifications & Reverb Pulse
    // Notifications routes moved to Modules/Notifications/routes/api.php

    // Finance OS Expansion & BI moved to Modules/Finance/routes/api.php

    // CRM & Sales Orders
    // CRM & Sales Orders moved to Modules/Crm/routes/api.php

    // Optional Inventory & Procurement
    // Inventory & Procurement routes moved to Modules/Inventory/routes/api.php

    // Workforce, Business Operations & Calendar
    // Operations & Payroll routes moved to Modules/Operations/routes/api.php

    // Document Vault & Support Desk moved to Modules/Documents/routes/api.php
});

// Architecturally Separate Super Admin Control Panel API
Route::prefix('admin')
    ->middleware(['auth:sanctum', 'super_admin'])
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
