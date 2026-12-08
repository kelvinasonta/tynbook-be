<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('collectng:run-chasers')->hourly();
Schedule::command('collectng:run-recurring')->dailyAt('06:00');
Schedule::command('collectng:run-recurring-bills')->dailyAt('06:15');
Schedule::command('collectng:apply-late-fees')->dailyAt('07:00');

Schedule::call(function () {
    $dueInvoices = \Modules\Invoicing\Models\Invoice::query()
        ->where('document_type', \Modules\Invoicing\Models\Invoice::DOC_INVOICE)
        ->where('status', \Modules\Invoicing\Models\Invoice::STATUS_DRAFT)
        ->whereNotNull('scheduled_send_at')
        ->where('scheduled_send_at', '<=', now())
        ->with(['business.owner', 'customer'])
        ->limit(100)
        ->get();

    $invoiceService = app(\Modules\Invoicing\Services\InvoiceService::class);
    foreach ($dueInvoices as $inv) {
        $actor = $inv->business?->owner;
        if (! $actor) {
            continue;
        }
        try {
            $invoiceService->sendDraftInvoice($inv, $actor);
            $inv->update(['scheduled_send_at' => null]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Scheduled invoice dispatch failed', [
                'invoice_id' => $inv->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
})->name('collectng:dispatch-scheduled-invoices')->everyFiveMinutes();
