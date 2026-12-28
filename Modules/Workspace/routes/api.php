<?php

use Illuminate\Support\Facades\Route;
use Modules\Workspace\Http\Controllers\ApprovalWorkflowController;
use Modules\Workspace\Http\Controllers\AuditLogController;
use Modules\Workspace\Http\Controllers\DataExportController;
use Modules\Workspace\Http\Controllers\DataOwnershipController;
use Modules\Workspace\Http\Controllers\ExportJobController;
use Modules\Workspace\Http\Controllers\LedgerInsightsController;
use Modules\Workspace\Http\Controllers\ModuleController;
use Modules\Workspace\Http\Controllers\OnboardingController;
use Modules\Workspace\Http\Controllers\OrganizationController;
use Modules\Workspace\Http\Controllers\RoleController;
use Modules\Workspace\Http\Controllers\TeamController;
use Modules\Workspace\Http\Controllers\WorkflowController;

Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/public/organizations/{organization}/logo', [OrganizationController::class, 'publicLogo']);
    Route::get('/public/invitations/{token}', [TeamController::class, 'showPublicInvitation']);
});

Route::post('/public/invitations/{token}/accept', [TeamController::class, 'acceptInvitation'])
    ->middleware('throttle:15,1');

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // Organization & Multi-Tenant Workspace Management
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::post('/organizations', [OrganizationController::class, 'store']);
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show']);
    Route::put('/organizations/{organization}', [OrganizationController::class, 'update']);
    Route::patch('/organizations/{organization}/invoice-preferences', [OrganizationController::class, 'updateInvoicePreferences']);
    Route::post('/organizations/{organization}/switch', [OrganizationController::class, 'switchActive']);
    Route::post('/organizations/{organization}/logo', [OrganizationController::class, 'uploadLogo']);
    Route::delete('/organizations/{organization}/logo', [OrganizationController::class, 'deleteLogo']);

    // Onboarding
    Route::get('/onboarding', [OnboardingController::class, 'status']);
    Route::put('/onboarding/step', [OnboardingController::class, 'updateStep']);
    Route::post('/onboarding/complete', [OnboardingController::class, 'complete']);
    Route::post('/onboarding/dismiss', [OnboardingController::class, 'dismiss']);

    // Team & Roles
    Route::get('/team', [TeamController::class, 'index']);
    Route::post('/team/invite', [TeamController::class, 'invite']);
    Route::post('/team/invitations', [TeamController::class, 'sendInvitation']);
    Route::post('/team/invitations/{invitation}/resend', [TeamController::class, 'resendInvitation']);
    Route::post('/team/invitations/{invitation}/revoke', [TeamController::class, 'revokeInvitation']);
    Route::patch('/team/{user}/role', [TeamController::class, 'updateRole']);
    Route::patch('/team/{user}/status', [TeamController::class, 'updateStatus']);
    Route::put('/team/{user}/permissions', [TeamController::class, 'updatePermissions']);
    Route::delete('/team/{user}', [TeamController::class, 'remove']);

    Route::get('/roles/catalog', [RoleController::class, 'catalog']);
    Route::get('/roles', [RoleController::class, 'index']);
    Route::post('/roles', [RoleController::class, 'store']);
    Route::put('/roles/{role}', [RoleController::class, 'update']);
    Route::delete('/roles/{role}', [RoleController::class, 'destroy']);

    // Modules & Tenancy
    Route::get('/modules', [ModuleController::class, 'index']);
    Route::put('/modules', [ModuleController::class, 'update']);

    // Shared Ledger Intelligence (directly accessible without Assistant)
    Route::get('/ledger/insights', [LedgerInsightsController::class, 'insights']);
    Route::get('/ledger/customers/{customer}/risk', [LedgerInsightsController::class, 'customerRisk']);
    Route::put('/modules/focus', [ModuleController::class, 'updateFocus']);
    Route::get('/tenancy/details', [ModuleController::class, 'tenancyDetails']);
    Route::post('/tenancy/backup', [ModuleController::class, 'createBackup']);
    Route::post('/tenancy/restore/{backup}', [ModuleController::class, 'restoreBackup']);

    // Workflows & Approvals
    Route::get('/workflows', [WorkflowController::class, 'index']);
    Route::post('/workflows', [WorkflowController::class, 'store']);
    Route::put('/workflows/{ruleId}', [WorkflowController::class, 'update']);
    Route::post('/workflows/{ruleId}/toggle', [WorkflowController::class, 'toggle']);
    Route::delete('/workflows/{ruleId}', [WorkflowController::class, 'destroy']);
    Route::post('/workflows/test-trigger', [WorkflowController::class, 'testTrigger']);

    Route::get('/approvals', [ApprovalWorkflowController::class, 'index']);
    Route::put('/approvals/policies/{actionKey}', [ApprovalWorkflowController::class, 'updatePolicy']);
    Route::post('/approvals/requests', [ApprovalWorkflowController::class, 'initiateRequest']);
    Route::post('/approvals/requests/{id}/decide', [ApprovalWorkflowController::class, 'decide']);

    // Exports, Data Ownership & Audit Logs
    Route::get('/exports/customers.csv', [DataExportController::class, 'customersCsv']);
    Route::get('/exports/invoices.csv', [DataExportController::class, 'invoicesCsv']);
    Route::get('/exports/transactions.csv', [DataExportController::class, 'transactionsCsv']);
    Route::get('/exports/expenses.csv', [DataExportController::class, 'expensesCsv']);
    Route::get('/exports/financial-report.csv', [DataExportController::class, 'financialReportCsv']);
    Route::get('/exports/documents.zip', [DataExportController::class, 'documentsZip']);
    Route::get('/exports/full-archive.zip', [DataExportController::class, 'fullArchiveZip']);
    Route::get('/exports/jobs', [ExportJobController::class, 'index']);
    Route::get('/exports/jobs/{exportJob:uuid}/download', [ExportJobController::class, 'download']);

    Route::get('/ownership', [DataOwnershipController::class, 'overview']);
    Route::put('/ownership/retention', [DataOwnershipController::class, 'updateRetention']);
    Route::post('/ownership/closure/request', [DataOwnershipController::class, 'requestClosure']);
    Route::post('/ownership/closure/cancel', [DataOwnershipController::class, 'cancelClosure']);
    Route::delete('/ownership/closure/purge', [DataOwnershipController::class, 'purgeOrganization']);

    Route::get('/audit-logs', [AuditLogController::class, 'index']);
    Route::get('/audit-logs/export.csv', [AuditLogController::class, 'exportCsv']);
});
