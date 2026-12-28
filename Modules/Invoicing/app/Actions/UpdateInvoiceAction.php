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
        if (in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)) {
            throw new \InvalidArgumentException('Cannot edit a paid or voided invoice.');
        }

        if (isset($validated['due_date']) && $invoice->issue_date) {
            $newDue = \Carbon\Carbon::parse((string) $validated['due_date'])->startOfDay();
            if ($newDue->lt($invoice->issue_date->copy()->startOfDay())) {
                throw new \InvalidArgumentException('Due date cannot be earlier than the invoice issue date.');
            }

            $today = now()->startOfDay();
            if ($invoice->status === Invoice::STATUS_OVERDUE && $newDue->gte($today)) {
                $validated['status'] = Invoice::STATUS_SENT;
            } elseif ($invoice->status === Invoice::STATUS_SENT && $newDue->lt($today)) {
                $validated['status'] = Invoice::STATUS_OVERDUE;
            }
        }

        $tracked = ['due_date', 'status', 'lpo_number', 'internal_approval_ref', 'payment_instructions', 'notes'];
        $before = [
            'due_date' => optional($invoice->due_date)->toDateString() ?? (string) $invoice->due_date,
            'status' => $invoice->status,
            'lpo_number' => $invoice->lpo_number,
            'internal_approval_ref' => $invoice->internal_approval_ref,
            'payment_instructions' => $invoice->payment_instructions,
            'notes' => $invoice->notes,
        ];

        $invoice->update($validated);
        $fresh = $invoice->fresh();
        $after = [
            'due_date' => optional($fresh->due_date)->toDateString() ?? (string) $fresh->due_date,
            'status' => $fresh->status,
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

        return $fresh->load(['customer', 'template', 'items', 'milestones', 'creditNotes', 'payments', 'chaserLogs']);
    }
}
