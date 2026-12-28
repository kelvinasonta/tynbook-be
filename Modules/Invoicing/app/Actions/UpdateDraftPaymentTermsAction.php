<?php

namespace Modules\Invoicing\Actions;

use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\PaymentTermsAdjustmentService;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class UpdateDraftPaymentTermsAction
{
    public function __construct(
        private readonly PaymentTermsAdjustmentService $terms,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        array $validated,
        ?string $ip = null,
    ): Invoice {
        $this->terms->guardDraftTermModification($invoice);

        $resolved = $this->terms->resolveInvoiceTerms($business, $validated + [
            'issue_date' => $invoice->issue_date?->toDateString(),
        ]);

        $invoice->update($resolved);
        $this->audit->log($business, $actor, 'invoice.payment_terms_updated', $invoice, $resolved, $ip);

        return $invoice->fresh(['customer', 'template', 'items', 'payments', 'chaserLogs']);
    }
}
