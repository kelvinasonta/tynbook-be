<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\Money;
use Modules\Workspace\Events\ApprovalDecidedEvent;
use Modules\Workspace\Events\ApprovalStagePendingEvent;
use Modules\Workspace\Events\TeamInvitationAcceptedEvent;
use Modules\Workspace\Events\TeamMemberUpdatedEvent;
use Modules\Workspace\Events\WorkflowEmailRequestedEvent;

class SendWorkspaceLifecycleEmailListener implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(
        private readonly EmailTemplateService $templates,
    ) {}

    public function handleApprovalStagePending(ApprovalStagePendingEvent $event): void
    {
        $approver = $event->approver;
        if (! filter_var($approver->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $approver->email,
            slug: 'approval_request',
            variables: [
                'approver_name' => $approver->first_name ?: $approver->name ?: 'there',
                'requester_name' => $event->actor->name,
                'business_name' => $event->business->name,
                'subject_title' => $event->subjectTitle,
                'amount' => $event->amountKobo !== null
                    ? Money::formatNaira($event->amountKobo)
                    : 'N/A',
                'approval_url' => "{$frontendBase}/org/{$event->business->uuid}/approvals",
            ],
            businessId: $event->business->id,
            userId: $approver->id,
            recipientName: $approver->name,
        );
    }

    public function handleApprovalDecided(ApprovalDecidedEvent $event): void
    {
        $requester = $event->requester;
        if (! filter_var($requester->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $requester->email,
            slug: 'approval_decided',
            variables: [
                'requester_name' => $requester->first_name ?: $requester->name ?: 'there',
                'decider_name' => $event->actor->name,
                'business_name' => $event->business->name,
                'subject_title' => $event->subjectTitle,
                'decision' => $event->decision,
                'decision_note' => $event->note ? "Note: {$event->note}" : 'No additional notes.',
                'approval_url' => "{$frontendBase}/org/{$event->business->uuid}/approvals",
            ],
            businessId: $event->business->id,
            userId: $requester->id,
            recipientName: $requester->name,
        );
    }

    public function handleTeamInvitationAccepted(TeamInvitationAcceptedEvent $event): void
    {
        $notifyUser = $event->notifyUser;
        if (! filter_var($notifyUser->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $notifyUser->email,
            slug: 'team_invitation_accepted',
            variables: [
                'owner_name' => $notifyUser->first_name ?: $notifyUser->name ?: 'there',
                'member_name' => $event->member->name,
                'member_email' => $event->member->email,
                'business_name' => $event->business->name,
                'role_name' => ucfirst((string) $event->invitation->role),
                'team_url' => "{$frontendBase}/org/{$event->business->uuid}/team",
            ],
            businessId: $event->business->id,
            userId: $notifyUser->id,
            recipientName: $notifyUser->name,
        );
    }

    public function handleTeamMemberUpdated(TeamMemberUpdatedEvent $event): void
    {
        $member = $event->member;
        if (! filter_var($member->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $workspaceUrl = $event->removed
            ? "{$frontendBase}/dashboard"
            : "{$frontendBase}/org/{$event->business->uuid}/dashboard";

        $this->templates->queue(
            toEmail: $member->email,
            slug: 'team_member_updated',
            variables: [
                'member_name' => $member->first_name ?: $member->name ?: 'there',
                'actor_name' => $event->actor->name,
                'business_name' => $event->business->name,
                'change_summary' => $event->changeSummary,
                'workspace_url' => $workspaceUrl,
            ],
            businessId: $event->business->id,
            userId: $member->id,
            recipientName: $member->name,
        );
    }

    public function handleWorkflowEmailRequested(WorkflowEmailRequestedEvent $event): void
    {
        if (! filter_var($event->toEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $this->templates->queue(
            toEmail: $event->toEmail,
            slug: 'workflow_notification',
            variables: [
                'business_name' => $event->business->name,
                'rule_name' => $event->ruleName,
                'event_key' => $event->eventKey,
                'message' => $event->message,
            ],
            businessId: $event->business->id,
        );
    }
}
