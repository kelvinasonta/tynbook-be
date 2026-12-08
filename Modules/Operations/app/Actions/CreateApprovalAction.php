<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Operations\Services\OperationsService;

class CreateApprovalAction
{
    public function __construct(
        private readonly OperationsService $operationsService,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): ApprovalRequest
    {
        if (! empty($validated['reviewer_id'])) {
            $this->operationsService->ensureBusinessMember($business, (int) $validated['reviewer_id'], 'reviewer_id');
        }

        $approval = ApprovalRequest::create([
            'subject_type' => trim($validated['subject_type']),
            'subject_id' => (int) $validated['subject_id'],
            'title' => trim($validated['title']),
            'description' => $validated['description'] ?? null,
            'amount_kobo' => (int) ($validated['amount_kobo'] ?? 0),
            'status' => 'pending',
            'requested_by' => $actor->id,
            'reviewer_id' => $validated['reviewer_id'] ?? null,
        ]);

        $this->audit->log($business, $actor, 'operations.approval_requested', $approval, [
            'subject_type' => $approval->subject_type,
            'subject_id' => $approval->subject_id,
            'amount_kobo' => $approval->amount_kobo,
        ], $ipAddress);

        $targetReviewerId = $approval->reviewer_id ?? $business->owner_id;
        $this->notifications->notify(
            $business,
            'approval.requested',
            "Approval Requested: {$approval->title}",
            "{$actor->name} submitted a {$approval->subject_type} approval request.",
            $targetReviewerId,
            $actor->id,
            'warning',
            '/operations',
            'ApprovalRequest',
            $approval->id,
            [
                'subject_type' => $approval->subject_type,
                'subject_id' => $approval->subject_id,
                'amount_kobo' => $approval->amount_kobo,
            ]
        );

        return $approval;
    }
}
