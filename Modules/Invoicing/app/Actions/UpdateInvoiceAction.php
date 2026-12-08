<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpdateInvoiceAction
{
    public function __construct(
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
        ?string $ipAddress = null
    ): Invoice {
        $tracked = ['due_date', 'lpo_number', 'internal_approval_ref', 'payment_instructions', 'notes'];
        $before = [
            'due_date' => optional($invoice->due_date)->toDateString() ?? (string) $invoice->due_date,
            'lpo_number' => $invoice->lpo_number,
            'internal_approval_ref' => $invoice->internal_approval_ref,
            'payment_instructions' => $invoice->payment_instructions,
            'notes' => $invoice->notes,
        ];

        $invoice->update($validated);
        $fresh = $invoice->fresh();
        $after = [
            'due_date' => optional($fresh->due_date)->toDateString() ?? (string) $fresh->due_date,
            'lpo_number' => $fresh->lpo_number,
            'internal_approval_ref' => $fresh->internal_approval_ref,
            'payment_instructions' => $fresh->payment_instructions,
            'notes' => $fresh->notes,
        ];
        $changes = AuditLogger::diff($before, $after, $tracked);

        if ($changes !== []) {
            $this->audit->log($business, $actor, 'invoice.updated', $fresh, [
                'invoice_number' => $fresh->invoice_number,
                'changes' => $changes,
            ], $ipAddress);
        }

        return $fresh->load(['customer', 'template', 'items', 'payments', 'chaserLogs']);
    }
}
