<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class RejectQuoteAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Business $business,
        Invoice $quote,
        User $actor,
        ?string $reason,
        ?string $ipAddress = null
    ): Invoice {
        $quote->update([
            'approval_status' => Invoice::APPROVAL_REJECTED,
            'rejected_reason' => $reason ?? 'Declined',
            'rejected_at' => now(),
        ]);

        $this->audit->log($business, $actor, 'quote.rejected', $quote, [
            'invoice_number' => $quote->invoice_number,
            'reason' => $quote->rejected_reason,
        ], $ipAddress);

        \Modules\Invoicing\Events\QuoteRespondedEvent::dispatch(
            $business,
            $quote,
            $actor,
            'declined',
            "Reason: {$quote->rejected_reason}",
        );

        return $quote->fresh(['customer', 'template', 'items', 'convertedInvoice']);
    }
}
