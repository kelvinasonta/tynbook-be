<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\Department;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\Project;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Money;
use Illuminate\Support\Facades\DB;

class UpdateExpenseAction
{
    public function __construct(
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        int $expenseId,
        User $actor,
        array $validated,
        ?string $ipAddress = null,
    ): Expense {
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

        $submitForApproval = (bool) ($validated['submit_for_approval'] ?? false);

        /** @var Expense $expense */
        $expense = DB::connection('tenant')->transaction(function () use (
            $business,
            $expenseId,
            $validated,
            $actor,
            $submitForApproval
        ): Expense {
            $locked = Expense::whereKey($expenseId)->lockForUpdate()->firstOrFail();

            abort_if(
                $locked->status === Expense::STATUS_DRAFT && (int) $locked->created_by !== (int) $actor->id,
                403,
                'This draft belongs to another team member.'
            );

            abort_if(
                ! in_array($locked->status, [Expense::STATUS_DRAFT, Expense::STATUS_REJECTED], true),
                422,
                'Only draft or rejected records can be edited.'
            );

            $updates = [];
            foreach ([
                'title',
                'category',
                'vendor_name',
                'supplier_id',
                'customer_id',
                'department_id',
                'project_id',
                'expense_date',
                'due_date',
                'payment_method',
                'reference',
                'notes',
            ] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updates[$field] = $validated[$field];
                }
            }

            if (array_key_exists('is_billable', $validated) && $validated['is_billable'] !== null) {
                $updates['is_billable'] = (bool) $validated['is_billable'];
            }

            foreach (['amount_kobo', 'tax_kobo', 'wht_kobo', 'wht_rate_bps'] as $intField) {
                if (array_key_exists($intField, $validated) && $validated[$intField] !== null) {
                    $updates[$intField] = (int) $validated[$intField];
                }
            }

            if (array_key_exists('due_date', $updates) && $updates['due_date'] !== null) {
                $effectiveExpenseDate = $updates['expense_date'] ?? $locked->expense_date;
                if ($effectiveExpenseDate) {
                    $expDate = \Carbon\Carbon::parse((string) $effectiveExpenseDate)->startOfDay();
                    $dueDate = \Carbon\Carbon::parse((string) $updates['due_date'])->startOfDay();
                    abort_if($dueDate->lt($expDate), 422, 'Due date cannot be earlier than the bill/expense date.');
                }
            }

            if ($submitForApproval) {
                $updates['status'] = Expense::STATUS_PENDING;
            } elseif ($locked->status === Expense::STATUS_REJECTED) {
                $updates['status'] = Expense::STATUS_DRAFT;
            }

            $locked->update($updates);

            if ($submitForApproval) {
                $activePolicy = $this->approvalWorkflows->findActivePolicy($business, 'expense.approve', (int) $locked->amount_kobo);
                if (! $activePolicy) {
                    ApprovalRequest::create([
                        'subject_type' => 'expense',
                        'subject_id' => $locked->id,
                        'title' => $locked->title,
                        'description' => $locked->notes ?? ($locked->vendor_name ? "Vendor: {$locked->vendor_name}" : null),
                        'amount_kobo' => $locked->amount_kobo,
                        'status' => 'pending',
                        'requested_by' => $actor->id,
                    ]);
                }
            }

            return $locked->fresh();
        });

        $this->audit->log($business, $actor, 'expenses.updated', $expense, [
            'expense_number' => $expense->expense_number,
            'amount_ngn' => Money::formatNaira($expense->amount_kobo),
            'status' => $expense->status,
        ], $ipAddress);

        return $expense;
    }
}
