<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class InitiateApprovalAction
{
    public function __construct(
        private readonly ApprovalWorkflowService $workflows,
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): array
    {
        $title = $validated['title'] ?? null;
        $amountKobo = (int) ($validated['amount_kobo'] ?? 0);
        $subjectId = (int) $validated['subject_id'];

        if ($validated['subject_type'] === 'invoice') {
            $inv = Invoice::where('business_id', $business->id)
                ->where('document_type', Invoice::DOC_INVOICE)
                ->findOrFail($subjectId);
            $title = $title ?: "{$inv->invoice_number} (".strtoupper($validated['action_key']).')';
            $amountKobo = $amountKobo ?: (int) $inv->net_payable_kobo;
        } elseif ($validated['subject_type'] === 'quote') {
            $inv = Invoice::where('business_id', $business->id)
                ->whereIn('document_type', [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA])
                ->findOrFail($subjectId);
            $title = $title ?: "{$inv->invoice_number} (".strtoupper($validated['action_key']).')';
            $amountKobo = $amountKobo ?: (int) $inv->net_payable_kobo;
        } elseif ($validated['subject_type'] === 'expense') {
            [$resolvedTitle, $resolvedAmount] = $this->tenancy->runForBusiness(
                $business,
                function () use ($subjectId, $title, $amountKobo, $validated): array {
                    $expense = Expense::findOrFail($subjectId);

                    return [
                        $title ?: "{$expense->expense_number} — {$expense->title} (".strtoupper($validated['action_key']).')',
                        $amountKobo ?: (int) $expense->amount_kobo,
                    ];
                }
            );
            $title = $resolvedTitle;
            $amountKobo = $resolvedAmount;
        } elseif ($validated['subject_type'] === 'purchase_order') {
            [$resolvedTitle, $resolvedAmount] = $this->tenancy->runForBusiness(
                $business,
                function () use ($subjectId, $title, $amountKobo, $validated): array {
                    $po = PurchaseOrder::findOrFail($subjectId);

                    return [
                        $title ?: "{$po->po_number} (".strtoupper($validated['action_key']).')',
                        $amountKobo ?: (int) $po->total_kobo,
                    ];
                }
            );
            $title = $resolvedTitle;
            $amountKobo = $resolvedAmount;
        } else {
            abort(422, 'Unsupported approval subject_type.');
        }

        $approval = $this->workflows->initiateChain(
            $business,
            $actor,
            $validated['action_key'],
            $validated['subject_type'],
            $subjectId,
            $title,
            $amountKobo,
            $validated['description'] ?? null,
            [],
            $ip
        );

        return $this->workflows->enrichRequests($business, $actor, collect([$approval]))->first();
    }
}
