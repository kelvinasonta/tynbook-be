<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\ApprovalRequest;
use Modules\Finance\Models\Expense;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Services\Money;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Illuminate\Support\Facades\DB;

class DecideExpenseAction
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly ApprovalWorkflowService $approvalWorkflows,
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
        if (! empty($validated['decision'])) {
            $targetStatus = (string) $validated['decision'];
        } else {
            $approved = (bool) ($validated['approve'] ?? false);
            $targetStatus = $approved
                ? (! empty($validated['mark_paid']) ? Expense::STATUS_PAID : Expense::STATUS_APPROVED)
                : Expense::STATUS_REJECTED;
        }

        $decisionNote = $validated['decision_note'] ?? null;

        $initial = Expense::whereKey($expenseId)->firstOrFail();

        abort_if(
            $initial->status === Expense::STATUS_DRAFT && (int) $initial->created_by !== (int) $actor->id,
            403,
            'This draft belongs to another team member.'
        );

        abort_if(
            in_array($initial->status, [Expense::STATUS_PAID, Expense::STATUS_REJECTED], true),
            422,
            "Expense has already been {$initial->status}."
        );

        abort_if(
            $initial->status === Expense::STATUS_APPROVED && $targetStatus === Expense::STATUS_APPROVED,
            422,
            'Expense is already approved.'
        );

        $pendingPolicyApproval = ApprovalRequest::query()
            ->where('subject_type', 'expense')
            ->where('subject_id', $initial->id)
            ->where('status', 'pending')
            ->whereNotNull('policy_id')
            ->latest('id')
            ->first();

        if ($targetStatus === Expense::STATUS_PAID && $initial->status !== Expense::STATUS_APPROVED) {
            $activePolicy = $pendingPolicyApproval !== null
                ? true
                : $this->approvalWorkflows->findActivePolicy($business, 'expense.approve', (int) $initial->amount_kobo) !== null;

            abort_if(
                $activePolicy,
                409,
                'This expense/bill requires multi-stage approval before it can be marked paid.'
            );
        }

        if ($pendingPolicyApproval && in_array($targetStatus, [Expense::STATUS_APPROVED, Expense::STATUS_REJECTED], true)) {
            $updatedApproval = $this->approvalWorkflows->decideStep(
                $business,
                (int) $pendingPolicyApproval->id,
                $actor,
                $targetStatus === Expense::STATUS_REJECTED ? 'rejected' : 'approved',
                is_string($decisionNote) ? $decisionNote : null,
                $ipAddress,
            );

            $expense = Expense::whereKey($expenseId)->firstOrFail();

            if ($updatedApproval->status === 'approved') {
                $this->notifications->pulse($business, 'expense.approved', [
                    'expense_id' => $expense->id,
                    'expense_number' => $expense->expense_number,
                    'status' => $expense->status,
                    'amount_kobo' => $expense->amount_kobo,
                ]);

                app(\Modules\Workspace\Services\WorkflowEngineService::class)->trigger($business, 'expense.approved', [
                    'entity_type' => 'expense',
                    'entity_id' => $expense->id,
                    'title' => $expense->title,
                    'reference' => $expense->expense_number,
                    'category' => $expense->category,
                    'vendor_name' => $expense->vendor_name,
                    'payment_method' => $expense->payment_method,
                    'amount_kobo' => (int) $expense->amount_kobo,
                    'amount' => Money::formatCurrency((int) $expense->amount_kobo, $business->currency ?? 'NGN'),
                    'actor_name' => $actor->name,
                    'notify_user_id' => $expense->created_by ?? $business->owner_id,
                ], $actor);
            }

            return $expense;
        }

        /** @var Expense $expense */
        $expense = DB::connection('tenant')->transaction(function () use (
            $expenseId,
            $targetStatus,
            $actor,
            $decisionNote
        ): Expense {
            $locked = Expense::whereKey($expenseId)->lockForUpdate()->firstOrFail();

            abort_if(
                $locked->status === Expense::STATUS_DRAFT && (int) $locked->created_by !== (int) $actor->id,
                403,
                'This draft belongs to another team member.'
            );

            abort_if(
                in_array($locked->status, [Expense::STATUS_PAID, Expense::STATUS_REJECTED], true),
                422,
                "Expense has already been {$locked->status}."
            );

            abort_if(
                $locked->status === Expense::STATUS_APPROVED && $targetStatus === Expense::STATUS_APPROVED,
                422,
                'Expense is already approved.'
            );

            $now = now();

            if ($targetStatus === Expense::STATUS_REJECTED) {
                $locked->update([
                    'status' => Expense::STATUS_REJECTED,
                ]);
            } elseif ($targetStatus === Expense::STATUS_PAID) {
                $locked->update([
                    'status' => Expense::STATUS_PAID,
                    'approved_by' => $locked->approved_by ?? $actor->id,
                    'approved_at' => $locked->approved_at ?? $now,
                    'paid_at' => $now,
                ]);
            } else {
                $locked->update([
                    'status' => Expense::STATUS_APPROVED,
                    'approved_by' => $actor->id,
                    'approved_at' => $now,
                ]);
            }

            ApprovalRequest::where('subject_type', 'expense')
                ->where('subject_id', $locked->id)
                ->where('status', 'pending')
                ->update([
                    'status' => $targetStatus === Expense::STATUS_REJECTED ? 'rejected' : 'approved',
                    'reviewer_id' => $actor->id,
                    'decision_note' => $decisionNote,
                    'reviewed_at' => $now,
                ]);

            return $locked->fresh();
        });

        if ($expense->created_by) {
            $statusLabel = match ($targetStatus) {
                Expense::STATUS_PAID => 'Paid',
                Expense::STATUS_APPROVED => 'Approved',
                default => 'Rejected',
            };

            $isBill = ($expense->entry_type ?? 'expense') === 'bill';
            $entityLabel = $isBill ? 'Bill' : 'Expense';
            $targetRoute = $isBill ? '/bills' : '/expenses';

            $this->notifications->notify(
                $business,
                "expense.{$targetStatus}",
                "{$entityLabel} {$statusLabel}: {$expense->expense_number}",
                "{$expense->title} (".Money::formatCurrency($expense->amount_kobo, $business->currency ?? 'NGN').") was marked {$statusLabel}.",
                (int) $expense->created_by,
                $actor->id,
                $targetStatus === Expense::STATUS_REJECTED ? 'warning' : 'success',
                $targetRoute,
                'expense',
                $expense->id,
                [
                    'expense_number' => $expense->expense_number,
                    'status' => $expense->status,
                    'decision_note' => $decisionNote,
                ]
            );

            $requester = \Modules\Auth\Models\User::find($expense->created_by);
            if ($requester && $requester->id !== $actor->id) {
                \Modules\Finance\Events\ExpenseDecidedEvent::dispatch(
                    $business,
                    (string) $expense->expense_number,
                    (string) $expense->title,
                    (int) $expense->amount_kobo,
                    (string) ($expense->entry_type ?? 'expense'),
                    $actor,
                    $requester,
                    strtolower($statusLabel),
                    $decisionNote,
                );
            }
        }

        $this->notifications->pulse($business, "expense.{$targetStatus}", [
            'expense_id' => $expense->id,
            'expense_number' => $expense->expense_number,
            'status' => $expense->status,
            'amount_kobo' => $expense->amount_kobo,
        ]);

        $this->audit->log($business, $actor, "expense.{$targetStatus}", $expense, [
            'expense_number' => $expense->expense_number,
            'status' => $expense->status,
            'amount_kobo' => $expense->amount_kobo,
            'decision_note' => $decisionNote,
        ], $ipAddress);

        if (in_array($targetStatus, [Expense::STATUS_APPROVED, Expense::STATUS_PAID], true)) {
            $eventKey = $targetStatus === Expense::STATUS_PAID ? 'expense.paid' : 'expense.approved';
            app(\Modules\Workspace\Services\WorkflowEngineService::class)->trigger($business, $eventKey, [
                'entity_type' => 'expense',
                'entity_id' => $expense->id,
                'title' => $expense->title,
                'reference' => $expense->expense_number,
                'category' => $expense->category,
                'vendor_name' => $expense->vendor_name,
                'payment_method' => $expense->payment_method,
                'amount_kobo' => (int) $expense->amount_kobo,
                'amount' => Money::formatCurrency((int) $expense->amount_kobo, $business->currency ?? 'NGN'),
                'actor_name' => $actor->name,
                'notify_user_id' => $expense->created_by ?? $business->owner_id,
            ], $actor);
        }

        return $expense;
    }
}
