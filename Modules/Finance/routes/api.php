<?php

use Illuminate\Support\Facades\Route;
use Modules\Finance\Http\Controllers\BusinessIntelligenceController;
use Modules\Finance\Http\Controllers\FinanceOsController;
use Modules\Finance\Http\Controllers\TaxReportController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::get('/reports/tax-summary', [TaxReportController::class, 'summary']);
    Route::get('/reports/tax-summary/csv', [TaxReportController::class, 'exportCsv']);

    // Finance OS Expansion (Expenses, Income, Virtual Accounts, Bank Reconciliation) & BI
    Route::get('/finance/overview', [FinanceOsController::class, 'overview']);
    Route::get('/finance/expenses', [FinanceOsController::class, 'listExpenses']);
    Route::post('/finance/expenses', [FinanceOsController::class, 'storeExpense']);
    Route::patch('/finance/expenses/{expenseId}', [FinanceOsController::class, 'updateExpense']);
    Route::post('/finance/expenses/{expenseId}/decide', [FinanceOsController::class, 'decideExpense']);
    Route::post('/finance/expenses/{expenseId}/attachment', [FinanceOsController::class, 'uploadExpenseAttachment']);
    Route::get('/finance/expenses/{expenseId}/attachment', [FinanceOsController::class, 'downloadExpenseAttachment']);
    Route::delete('/finance/expenses/{expenseId}/attachment', [FinanceOsController::class, 'deleteExpenseAttachment']);
    Route::delete('/finance/expenses/{expenseId}', [FinanceOsController::class, 'deleteExpense']);
    Route::post('/finance/expenses/{expenseId}/convert-to-invoice', [FinanceOsController::class, 'convertExpenseToInvoice']);
    Route::post('/finance/bills/from-po/{poId}', [FinanceOsController::class, 'convertPoToBill']);
    Route::get('/finance/recurring-bills', [FinanceOsController::class, 'listRecurringBills']);
    Route::post('/finance/recurring-bills', [FinanceOsController::class, 'storeRecurringBill']);
    Route::patch('/finance/recurring-bills/{billId}', [FinanceOsController::class, 'updateRecurringBill']);
    Route::patch('/finance/recurring-bills/{billId}/toggle', [FinanceOsController::class, 'toggleRecurringBill']);
    Route::post('/finance/recurring-bills/{billId}/run', [FinanceOsController::class, 'runRecurringBill']);
    Route::delete('/finance/recurring-bills/{billId}', [FinanceOsController::class, 'deleteRecurringBill']);
    Route::get('/finance/income', [FinanceOsController::class, 'listIncome']);
    Route::post('/finance/income', [FinanceOsController::class, 'storeIncome']);
    Route::get('/finance/virtual-accounts', [FinanceOsController::class, 'listVirtualAccounts']);
    Route::post('/finance/virtual-accounts', [FinanceOsController::class, 'createVirtualAccount']);
    Route::get('/finance/bank-transactions', [FinanceOsController::class, 'listBankTransactions']);
    Route::post('/finance/bank-transactions', [FinanceOsController::class, 'storeBankTransaction']);
    Route::post('/finance/bank-transactions/{transactionId}/reconcile', [FinanceOsController::class, 'reconcileTransaction']);
    Route::get('/bi/dashboard', [BusinessIntelligenceController::class, 'dashboard']);
});
