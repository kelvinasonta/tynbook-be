<?php

use Illuminate\Support\Facades\Route;
use Modules\Invoicing\Http\Controllers\ChaserController;
use Modules\Invoicing\Http\Controllers\CustomerPortalController;
use Modules\Invoicing\Http\Controllers\InvoiceAiController;
use Modules\Invoicing\Http\Controllers\InvoiceController;
use Modules\Invoicing\Http\Controllers\PublicInvoiceController;
use Modules\Invoicing\Http\Controllers\QuoteController;
use Modules\Invoicing\Http\Controllers\ReceiptController;
use Modules\Invoicing\Http\Controllers\RecurringInvoiceController;

Route::middleware(['throttle:60,1'])->group(function (): void {
    Route::get('/public/invoices/{token}', [PublicInvoiceController::class, 'show']);
    Route::get('/public/receipts/{token}', [PublicInvoiceController::class, 'showReceipt']);
    Route::get('/public/receipts/{token}/pdf', [PublicInvoiceController::class, 'receiptPdf']);
    Route::get('/public/portal/{token}', [CustomerPortalController::class, 'showPublic']);
});

Route::post('/public/invoices/{token}/transfer-proof', [PublicInvoiceController::class, 'submitTransferProof'])
    ->middleware('throttle:10,1');
Route::post('/public/invoices/{token}/checkout', [PublicInvoiceController::class, 'initializeCheckout'])
    ->middleware('throttle:15,1');
Route::post('/public/invoices/{token}/quote-options', [PublicInvoiceController::class, 'updateQuoteOptions'])
    ->middleware('throttle:30,1');
Route::post('/public/invoices/{token}/quote-accept', [PublicInvoiceController::class, 'acceptQuoteWithSignature'])
    ->middleware('throttle:15,1');
Route::post('/public/invoices/{token}/quote-counter', [PublicInvoiceController::class, 'submitQuoteCounterOffer'])
    ->middleware('throttle:15,1');

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // Products & Services Catalog (used by Invoices & Quotes)
    if (class_exists(\Modules\Inventory\Http\Controllers\CatalogItemController::class)) {
        $catalogCtrl = \Modules\Inventory\Http\Controllers\CatalogItemController::class;
        Route::get('/catalog-items', [$catalogCtrl, 'index']);
        Route::post('/catalog-items', [$catalogCtrl, 'store']);
        Route::put('/catalog-items/{catalogItem}', [$catalogCtrl, 'update']);
        Route::delete('/catalog-items/{catalogItem}', [$catalogCtrl, 'destroy']);
    }

    // Recurring Invoices
    Route::get('/recurring-invoices', [RecurringInvoiceController::class, 'index']);
    Route::post('/recurring-invoices/import/inspect', [RecurringInvoiceController::class, 'inspectImport']);
    Route::post('/recurring-invoices/import', [RecurringInvoiceController::class, 'import']);
    Route::post('/recurring-invoices', [RecurringInvoiceController::class, 'store']);
    Route::get('/recurring-invoices/{recurringInvoice}', [RecurringInvoiceController::class, 'show']);
    Route::put('/recurring-invoices/{recurringInvoice}', [RecurringInvoiceController::class, 'update']);
    Route::post('/recurring-invoices/{recurringInvoice}/pause', [RecurringInvoiceController::class, 'pause']);
    Route::post('/recurring-invoices/{recurringInvoice}/resume', [RecurringInvoiceController::class, 'resume']);
    Route::post('/recurring-invoices/{recurringInvoice}/cancel', [RecurringInvoiceController::class, 'cancel']);
    Route::post('/recurring-invoices/{recurringInvoice}/generate-now', [RecurringInvoiceController::class, 'generateNow']);
    Route::get('/recurring-invoices/{recurringInvoice}/history', [RecurringInvoiceController::class, 'history']);

    // Invoices
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::get('/invoices/export', [InvoiceController::class, 'export']);
    Route::get('/invoices/export/csv', [InvoiceController::class, 'exportCsv']);
    Route::post('/invoices/import/inspect', [InvoiceController::class, 'inspectImport']);
    Route::post('/invoices/import', [InvoiceController::class, 'import']);
    Route::post('/invoices/bulk-delete-drafts', [InvoiceController::class, 'bulkDestroyDrafts']);
    Route::post('/invoices/ai/draft', [InvoiceAiController::class, 'draft'])->middleware('throttle:20,1');
    Route::post('/invoices', [InvoiceController::class, 'store']);
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::put('/invoices/{invoice}', [InvoiceController::class, 'update']);
    Route::patch('/invoices/{invoice}/template', [InvoiceController::class, 'setTemplate']);
    Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf']);
    Route::post('/invoices/{invoice}/send', [InvoiceController::class, 'send']);
    Route::post('/invoices/{invoice}/credit-approve', [InvoiceController::class, 'creditApprove']);
    Route::post('/invoices/{invoice}/credit-reject', [InvoiceController::class, 'creditReject']);
    Route::get('/invoices/{invoice}/einvoice', [InvoiceController::class, 'einvoice']);
    Route::post('/invoices/{invoice}/einvoice/prepare', [InvoiceController::class, 'prepareEinvoice']);
    Route::post('/invoices/{invoice}/einvoice/submit', [InvoiceController::class, 'submitEinvoice']);
    Route::post('/invoices/{invoice}/email', [InvoiceController::class, 'email']);
    Route::post('/invoices/{invoice}/regenerate-link', [InvoiceController::class, 'regenerateLink']);
    Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void']);
    Route::post('/invoices/{invoice}/dispute', [InvoiceController::class, 'dispute']);
    Route::patch('/invoices/{invoice}/chaser-pause', [InvoiceController::class, 'setChaserPause']);
    Route::patch('/invoices/{invoice}/schedule', [InvoiceController::class, 'setSchedule']);
    Route::post('/invoices/{invoice}/wht-credit-note', [InvoiceController::class, 'whtCreditNote']);
    Route::post('/invoices/{invoice}/apply-late-fee', [InvoiceController::class, 'applyLateFee']);
    Route::patch('/invoices/{invoice}/payment-terms', [InvoiceController::class, 'updateDraftPaymentTerms']);
    Route::post('/invoices/{invoice}/make-recurring', [InvoiceController::class, 'makeRecurring']);
    Route::post('/invoices/{invoice}/whatsapp', [InvoiceController::class, 'whatsappLink']);
    Route::get('/invoices/{invoice}/guard-check', [InvoiceController::class, 'guardCheck']);
    Route::put('/invoices/{invoice}/milestones', [InvoiceController::class, 'syncMilestones']);
    Route::post('/invoices/{invoice}/credit-notes', [InvoiceController::class, 'issueCreditNote']);
    Route::get('/customers/{customer}/portal-link', [CustomerPortalController::class, 'portalLink']);

    Route::put('/settings/payment-terms', [InvoiceController::class, 'updatePaymentTermsSettings']);

    // Quotations & Proforma Invoices
    Route::get('/quotes', [QuoteController::class, 'index']);
    Route::post('/quotes/import/inspect', [QuoteController::class, 'inspectImport']);
    Route::post('/quotes/import', [QuoteController::class, 'import']);
    Route::post('/quotes/bulk-delete-drafts', [QuoteController::class, 'bulkDestroyDrafts']);
    Route::post('/quotes', [QuoteController::class, 'store']);
    Route::get('/quotes/{quote}', [QuoteController::class, 'show']);
    Route::post('/quotes/{quote}/send', [QuoteController::class, 'send']);
    Route::post('/quotes/{quote}/approve', [QuoteController::class, 'approve']);
    Route::post('/quotes/{quote}/reject', [QuoteController::class, 'reject']);
    Route::post('/quotes/{quote}/convert', [QuoteController::class, 'convert']);

    // Receipts
    Route::get('/receipts', [ReceiptController::class, 'index']);
    Route::get('/receipts/{receipt}', [ReceiptController::class, 'show']);
    Route::patch('/receipts/{receipt}/template', [ReceiptController::class, 'setTemplate']);
    Route::get('/receipts/{receipt}/pdf', [ReceiptController::class, 'pdf']);
    Route::post('/receipts/{receipt}/send', [ReceiptController::class, 'send']);
    Route::post('/receipts/{receipt}/regenerate-link', [ReceiptController::class, 'regenerateLink']);

    // Automated Chasers & Customer Communication Preferences
    Route::get('/customers/{customer}/communications', [ChaserController::class, 'customerHistory']);
    Route::put('/customers/{customer}/communication-preferences', [ChaserController::class, 'updateCustomerPreferences']);
    Route::get('/chasers/rules', [ChaserController::class, 'rules']);
    Route::post('/chasers/rules', [ChaserController::class, 'storeRule']);
    Route::patch('/chasers/rules/{chaserRule}', [ChaserController::class, 'updateRule']);
    Route::delete('/chasers/rules/{chaserRule}', [ChaserController::class, 'deleteRule']);
    Route::get('/chasers/upcoming', [ChaserController::class, 'upcoming']);
    Route::get('/chasers/promises', [ChaserController::class, 'promises']);
    Route::get('/chasers/payer-profiles', [ChaserController::class, 'payerProfiles']);
    Route::get('/chasers/logs', [ChaserController::class, 'logs']);
    Route::post('/chasers/logs/{chaserLog}/retry', [ChaserController::class, 'retryLog']);
    Route::get('/chasers/settings', [ChaserController::class, 'channelSettings']);
    Route::put('/chasers/settings', [ChaserController::class, 'updateChannelSettings']);
    Route::post('/chasers/run', [ChaserController::class, 'runNow']);
});
