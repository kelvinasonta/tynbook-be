<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Services\Money;
use Illuminate\Support\Facades\DB;

class DecideExpenseAction
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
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
        if (! empty($validated['decision'])) {
            $targetStatus = (string) $validated['decision'];
        } else {
            $approved = (bool) ($validated['approve'] ?? false);
            $targetStatus = $approved
                ? (! empty($validated['mark_paid']) ? Expense::STATUS_PAID : Expense::STATUS_APPROVED)
                : Expense::STATUS_REJECTED;
        }

        $decisionNote = $validated['decision_note'] ?? null;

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

        return $expense;
    }
}
