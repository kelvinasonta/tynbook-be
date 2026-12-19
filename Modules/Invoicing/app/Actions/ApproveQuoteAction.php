<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Workspace\Services\WorkflowEngineService;

class ApproveQuoteAction
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        Invoice $quote,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): Invoice {
        $quote->update([
            'approval_status' => Invoice::APPROVAL_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'rejected_reason' => null,
            'rejected_at' => null,
            'lpo_number' => $validated['lpo_number'] ?? $quote->lpo_number,
            'internal_approval_ref' => $validated['internal_approval_ref'] ?? $quote->internal_approval_ref,
        ]);

        $this->audit->log($business, $actor, 'quote.approved', $quote, [
            'invoice_number' => $quote->invoice_number,
            'lpo_number' => $quote->lpo_number,
            'internal_approval_ref' => $quote->internal_approval_ref,
        ], $ipAddress);

        $this->workflows->trigger($business, 'quote.approved', [
            'entity_type' => 'quote',
            'entity_id' => $quote->id,
            'quote_number' => $quote->invoice_number,
            'amount_kobo' => $quote->net_payable_kobo,
        ], $actor);

        $this->notifications->pulse($business, 'quote.approved', [
            'quote_id' => $quote->id,
            'quote_number' => $quote->invoice_number,
        ]);

        \Modules\Invoicing\Events\QuoteRespondedEvent::dispatch(
            $business,
            $quote,
            $actor,
            'approved',
            $quote->lpo_number ? "LPO: {$quote->lpo_number}" : 'No additional notes.',
        );

        return $quote->fresh(['customer', 'template', 'items', 'approver:id,name,email', 'convertedInvoice']);
    }
}
