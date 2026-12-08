<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Illuminate\Support\Facades\DB;

class DecideApprovalAction
{
    public function __construct(
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{error: string|null, approval: ApprovalRequest, expense: Expense|null}
     */
    public function execute(Business $business, User $actor, int $id, array $validated, ?string $ipAddress = null): array
    {
        $decision = (string) ($validated['decision'] ?? $validated['status']);

        $existing = ApprovalRequest::with('steps')->find($id);
        if ($existing && $existing->steps->isNotEmpty()) {
            $updated = $this->approvalWorkflows->decideStep(
                $business,
                $id,
                $actor,
                $decision,
                $validated['decision_note'] ?? null,
                $ipAddress
            );

            $expense = $updated->subject_type === 'expense'
                ? Expense::find($updated->subject_id)
                : null;

            return [
                'error' => null,
                'approval' => $updated,
                'expense' => $expense,
            ];
        }

        $result = DB::connection('tenant')->transaction(function () use ($id, $decision, $validated, $actor): array {
            $approval = ApprovalRequest::whereKey($id)->lockForUpdate()->first();
            if (! $approval) {
                abort(404, 'Approval request not found.');
            }

            if ($approval->status !== 'pending') {
                return [
                    'error' => 'This approval request has already been decided.',
                    'approval' => $approval,
                    'expense' => null,
                ];
            }

            $approval->forceFill([
                'status' => $decision,
                'reviewer_id' => $actor->id,
                'decision_note' => $validated['decision_note'] ?? null,
                'reviewed_at' => now(),
            ])->save();

            $expense = null;
            if ($approval->subject_type === 'expense') {
                $expense = Expense::whereKey($approval->subject_id)->lockForUpdate()->first();
                if ($expense) {
                    if ($decision === 'approved') {
                        $expense->forceFill([
                            'status' => Expense::STATUS_APPROVED,
                            'approved_by' => $actor->id,
                            'approved_at' => now(),
                        ])->save();
                    } else {
                        $expense->forceFill([
                            'status' => Expense::STATUS_REJECTED,
                        ])->save();
                    }
                    $expense = $expense->fresh();
                }
            }

            return [
                'error' => null,
                'approval' => $approval->fresh(),
                'expense' => $expense,
            ];
        });

        if ($result['error'] !== null) {
            return $result;
        }

        /** @var ApprovalRequest $approval */
        $approval = $result['approval'];

        $this->audit->log($business, $actor, "operations.approval_{$decision}", $approval, [
            'subject_type' => $approval->subject_type,
            'subject_id' => $approval->subject_id,
            'decision' => $decision,
        ], $ipAddress);

        $this->notifications->notify(
            $business,
            "approval.{$decision}",
            'Approval '.ucfirst($decision).": {$approval->title}",
            "{$actor->name} {$decision} your {$approval->subject_type} request."
            .($approval->decision_note ? " Note: {$approval->decision_note}" : ''),
            $approval->requested_by,
            $actor->id,
            $decision === 'approved' ? 'success' : 'warning',
            '/operations',
            'ApprovalRequest',
            $approval->id,
            [
                'decision' => $decision,
                'subject_type' => $approval->subject_type,
                'subject_id' => $approval->subject_id,
            ]
        );

        $this->notifications->pulse($business, "operations.approval_{$decision}", [
            'approval_id' => $approval->id,
            'subject_type' => $approval->subject_type,
            'subject_id' => $approval->subject_id,
            'decision' => $decision,
        ]);

        return $result;
    }
}
