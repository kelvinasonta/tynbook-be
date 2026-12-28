<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Support\Str;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceView;

class RecordInvoiceViewAction
{
    public function execute(Invoice $invoice, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        $ipHash = hash('sha256', (string) ($ipAddress ?: 'unknown'));

        // Deduplicate rapid reloads from the same client within 5 minutes
        $recentlyViewed = InvoiceView::where('invoice_id', $invoice->id)
            ->where('ip_hash', $ipHash)
            ->where('viewed_at', '>=', now()->subMinutes(5))
            ->exists();

        if ($recentlyViewed) {
            return;
        }

        $now = now();
        InvoiceView::create([
            'business_id' => $invoice->business_id,
            'invoice_id' => $invoice->id,
            'ip_hash' => $ipHash,
            'user_agent' => $userAgent ? Str::limit($userAgent, 255, '') : null,
            'viewed_at' => $now,
        ]);

        Invoice::where('id', $invoice->id)->update([
            'view_count' => (int) $invoice->view_count + 1,
            'last_viewed_at' => $now,
        ]);
    }
}
