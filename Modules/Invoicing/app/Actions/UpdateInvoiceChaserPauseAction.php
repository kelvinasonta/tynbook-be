<?php

namespace Modules\Invoicing\Actions;

use Modules\Invoicing\Models\Invoice;

class UpdateInvoiceChaserPauseAction
{
    public function execute(Invoice $invoice, bool $paused): Invoice
    {
        $invoice->update(['chaser_paused' => $paused]);

        return $invoice->fresh([
            'customer',
            'template',
            'items',
            'milestones',
            'creditNotes',
            'payments.receipt',
            'chaserLogs.rule',
        ]);
    }
}
