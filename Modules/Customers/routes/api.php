<?php

use Illuminate\Support\Facades\Route;
use Modules\Customers\Http\Controllers\CustomerController;
use Modules\Customers\Http\Controllers\CustomerImportOAuthController;
use Modules\Customers\Http\Controllers\DebtorLedgerController;

Route::middleware('throttle:15,1')->group(function (): void {
    Route::get('/customers/import/oauth/{provider}/callback', [CustomerImportOAuthController::class, 'callback']);
});

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::get('/customers/import/providers', [CustomerImportOAuthController::class, 'providers']);
    Route::post('/customers/import/oauth/{provider}/connect', [CustomerImportOAuthController::class, 'connect']);
    Route::get('/customers/export', [CustomerController::class, 'export']);
    Route::post('/customers/import/inspect', [CustomerController::class, 'inspectImport']);
    Route::post('/customers/import', [CustomerController::class, 'import']);
    Route::post('/customers/bulk-delete', [CustomerController::class, 'bulkDestroy']);
    Route::apiResource('customers', CustomerController::class);
    Route::post('/customers/{customer}/credit-check', [CustomerController::class, 'creditCheck']);

    Route::get('/debtors', [DebtorLedgerController::class, 'index']);
    Route::get('/debtors/export.csv', [DebtorLedgerController::class, 'exportCsv']);
    Route::get('/debtors/{customer}/statement', [DebtorLedgerController::class, 'statement']);
});
