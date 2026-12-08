<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class RecordWhtCreditNoteAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        string $creditNoteNumber,
        ?string $ipAddress = null
    ): Invoice {
        $invoice->update([
            'wht_credit_note_number' => $creditNoteNumber,
            'wht_credit_note_received_at' => now(),
        ]);

        $this->audit->log($business, $actor, 'invoice.wht_credit_note_recorded', $invoice, [
            'wht_credit_note_number' => $creditNoteNumber,
        ], $ipAddress);

        return $invoice->fresh(['customer', 'items', 'payments', 'chaserLogs']);
    }
}
