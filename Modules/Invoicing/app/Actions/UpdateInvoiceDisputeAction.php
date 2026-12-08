<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpdateInvoiceDisputeAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        bool $isDisputed,
        ?string $disputeReason,
        ?string $ipAddress = null
    ): Invoice {
        $invoice->update([
            'is_disputed' => $isDisputed,
            'dispute_reason' => $isDisputed ? $disputeReason : null,
        ]);

        $this->audit->log($business, $actor, 'invoice.dispute_updated', $invoice, [
            'is_disputed' => $invoice->is_disputed,
            'dispute_reason' => $invoice->dispute_reason,
        ], $ipAddress);

        return $invoice->fresh(['customer', 'items', 'payments', 'chaserLogs']);
    }
}
