<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Workspace\Models\ApprovalRequest;
use Modules\Operations\Models\Department;
use Modules\Finance\Models\Expense;
use Modules\Operations\Models\Project;
use Modules\Inventory\Models\Supplier;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Finance\Services\FinanceOsService;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Services\Money;
use Modules\Workspace\Services\RoleService;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Support\Facades\DB;

class CreateExpenseAction
{
    public function __construct(
        private readonly FinanceOsService $financeOs,
        private readonly WorkflowEngineService $workflows,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{expense: Expense, approval_request: ApprovalRequest|null}
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): array
    {
        if (! empty($validated['supplier_id'])) {
            abort_if(! Supplier::whereKey((int) $validated['supplier_id'])->exists(), 422, 'Selected supplier was not found.');
        }
        if (! empty($validated['customer_id'])) {
            abort_if(
                ! Customer::where('business_id', $business->id)->whereKey((int) $validated['customer_id'])->exists(),
                422,
                'Selected customer was not found.'
            );
        }
        if (! empty($validated['department_id'])) {
            abort_if(! Department::whereKey((int) $validated['department_id'])->exists(), 422, 'Selected department was not found.');
        }
        if (! empty($validated['project_id'])) {
            abort_if(! Project::whereKey((int) $validated['project_id'])->exists(), 422, 'Selected project was not found.');
        }

        $entryType = (string) ($validated['entry_type'] ?? 'expense');
        $activeExpensePolicy = $this->approvalWorkflows->findActivePolicy($business, 'expense.approve', (int) $validated['amount_kobo']);
        $canAutoPay = $entryType === 'expense'
            && ! empty($validated['mark_paid'])
            && $activeExpensePolicy === null
            && app(RoleService::class)->hasPermission($business, $actor, 'expenses.approve');
        $submitForApproval = ! $canAutoPay
            && ((bool) ($validated['submit_for_approval'] ?? false) || $activeExpensePolicy !== null);
        $approvalRequest = null;

        /** @var Expense $expense */
        $expense = DB::transaction(fn (): Expense => DB::connection('tenant')->transaction(function () use (
            $business,
            $validated,
            $actor,
            $entryType,
            $canAutoPay,
            $submitForApproval,
            $activeExpensePolicy,
            &$approvalRequest
        ): Expense {
            // Lock parent business row to serialize sequence numbering across concurrent requests.
            Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $prefix = $entryType === 'bill' ? 'BIL' : 'EXP';
            $expenseNumber = $this->financeOs->nextSequenceNumber($prefix, Expense::class, 'expense_number');
            $now = now();

            $created = Expense::create([
                'expense_number' => $expenseNumber,
                'entry_type' => $entryType,
                'title' => $validated['title'],
                'category' => $validated['category'],
                'vendor_name' => $validated['vendor_name'] ?? null,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'customer_id' => $validated['customer_id'] ?? null,
                'is_billable' => (bool) ($validated['is_billable'] ?? false),
                'department_id' => $validated['department_id'] ?? null,
                'project_id' => $validated['project_id'] ?? null,
                'amount_kobo' => (int) $validated['amount_kobo'],
                'tax_kobo' => (int) ($validated['tax_kobo'] ?? 0),
                'wht_kobo' => (int) ($validated['wht_kobo'] ?? 0),
                'wht_rate_bps' => (int) ($validated['wht_rate_bps'] ?? 0),
                'expense_date' => $validated['expense_date'],
                'due_date' => $validated['due_date'] ?? null,
                'payment_method' => $validated['payment_method'] ?? 'bank_transfer',
                'reference' => $validated['reference'] ?? null,
                'status' => $canAutoPay
                    ? Expense::STATUS_PAID
                    : ($submitForApproval ? Expense::STATUS_PENDING : Expense::STATUS_DRAFT),
                'approved_by' => $canAutoPay ? $actor->id : null,
                'approved_at' => $canAutoPay ? $now : null,
                'paid_at' => $canAutoPay ? $now : null,
                'created_by' => $actor->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($submitForApproval && ! $activeExpensePolicy) {
                $approvalRequest = ApprovalRequest::create([
                    'subject_type' => 'expense',
                    'subject_id' => $created->id,
                    'title' => $created->title,
                    'description' => $created->notes ?? ($created->vendor_name ? "Vendor: {$created->vendor_name}" : null),
                    'amount_kobo' => $created->amount_kobo,
                    'status' => 'pending',
                    'requested_by' => $actor->id,
                ]);
            }

            return $created;
        }));

        if ($submitForApproval && $activeExpensePolicy) {
            $gate = $this->approvalWorkflows->evaluateGate(
                $business,
                $actor,
                'expense.approve',
                'expense',
                $expense->id,
                "{$expense->expense_number}: {$expense->title}",
                (int) $expense->amount_kobo,
                $expense->notes ?? ($expense->vendor_name ? "Vendor: {$expense->vendor_name}" : null),
                ['expense_number' => $expense->expense_number],
                $ipAddress
            );
            $approvalRequest = $gate['approval_request'];
        }

        if ($submitForApproval) {
            $this->workflows->trigger($business, 'expense.approval_requested', [
                'entity_type' => 'expense',
                'entity_id' => $expense->id,
                'expense_id' => $expense->id,
                'expense_number' => $expense->expense_number,
                'title' => $expense->title,
                'category' => $expense->category,
                'amount_kobo' => $expense->amount_kobo,
                'amount' => Money::formatNaira($expense->amount_kobo),
                'notify_user_id' => $business->owner_id,
            ], $actor);
        }

        $this->notifications->pulse($business, 'expense.created', [
            'expense_id' => $expense->id,
            'expense_number' => $expense->expense_number,
            'title' => $expense->title,
            'amount_kobo' => $expense->amount_kobo,
            'status' => $expense->status,
        ]);

        $this->audit->log($business, $actor, 'expense.created', $expense, [
            'expense_number' => $expense->expense_number,
            'amount_kobo' => $expense->amount_kobo,
            'status' => $expense->status,
            'submit_for_approval' => $submitForApproval,
        ], $ipAddress);

        return [
            'expense' => $expense,
            'approval_request' => $approvalRequest,
        ];
    }
}
