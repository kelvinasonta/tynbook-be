<?php

namespace Modules\Notifications\Listeners;

use App\Events\DataExportCompletedEvent;
use App\Events\DataExportFailedEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Auth\Models\User;
use Modules\Documents\Events\SupportTicketCreatedEvent;
use Modules\Documents\Events\SupportTicketRepliedEvent;
use Modules\Notifications\Services\EmailTemplateService;

class SendSupportAndExportEmailListener implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(
        private readonly EmailTemplateService $templates,
    ) {}

    public function handleSupportTicketCreated(SupportTicketCreatedEvent $event): void
    {
        $actor = $event->actor;
        if (! filter_var($actor->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $actor->email,
            slug: 'support_ticket_created',
            variables: [
                'user_name' => $actor->first_name ?: $actor->name ?: 'there',
                'business_name' => $event->business->name,
                'ticket_number' => $event->ticket->ticket_number,
                'subject' => $event->ticket->subject,
                'ticket_url' => "{$frontendBase}/org/{$event->business->uuid}/support",
            ],
            businessId: $event->business->id,
            userId: $actor->id,
            recipientName: $actor->name,
        );
    }

    public function handleSupportTicketReplied(SupportTicketRepliedEvent $event): void
    {
        $ticket = $event->ticket;
        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        if ($event->isAdminReply) {
            $recipient = $ticket->user;
            if (! $recipient || ! filter_var($recipient->email, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            $bizUuid = $ticket->business?->uuid;
            $ticketUrl = $bizUuid ? "{$frontendBase}/org/{$bizUuid}/support" : "{$frontendBase}/dashboard";

            $this->templates->queue(
                toEmail: $recipient->email,
                slug: 'support_ticket_replied',
                variables: [
                    'recipient_name' => $recipient->first_name ?: $recipient->name ?: 'there',
                    'replier_name' => $event->replier->name,
                    'ticket_number' => $ticket->ticket_number,
                    'subject' => $ticket->subject,
                    'status' => ucfirst(str_replace('_', ' ', (string) $ticket->status)),
                    'reply_message' => $event->replyMessage,
                    'ticket_url' => $ticketUrl,
                ],
                businessId: $ticket->business_id,
                userId: $recipient->id,
                recipientName: $recipient->name,
            );

            return;
        }

        $assignee = $ticket->assigned_to ? User::find($ticket->assigned_to) : null;
        $targetEmail = ($assignee && filter_var($assignee->email, FILTER_VALIDATE_EMAIL))
            ? $assignee->email
            : (string) config('mail.from.address', '');

        if ($targetEmail === '' || $targetEmail === $event->replier->email || ! filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $this->templates->queue(
            toEmail: $targetEmail,
            slug: 'support_ticket_replied',
            variables: [
                'recipient_name' => $assignee?->first_name ?: $assignee?->name ?: 'Support Team',
                'replier_name' => $event->replier->name,
                'ticket_number' => $ticket->ticket_number,
                'subject' => $ticket->subject,
                'status' => ucfirst(str_replace('_', ' ', (string) $ticket->status)),
                'reply_message' => $event->replyMessage,
                'ticket_url' => "{$frontendBase}/admin",
            ],
            businessId: $ticket->business_id,
            userId: $assignee?->id,
            recipientName: $assignee?->name ?? 'Support Team',
        );
    }

    public function handleExportCompleted(DataExportCompletedEvent $event): void
    {
        $job = $event->exportJob;
        $user = $job->user;
        if (! $user || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $user->email,
            slug: 'data_export_ready',
            variables: [
                'user_name' => $user->first_name ?: $user->name ?: 'there',
                'business_name' => $job->business->name,
                'filename' => $event->filename,
                'download_url' => "{$frontendBase}/org/{$job->business->uuid}/data-ownership",
            ],
            businessId: $job->business_id,
            userId: $user->id,
            recipientName: $user->name,
        );
    }

    public function handleExportFailed(DataExportFailedEvent $event): void
    {
        $job = $event->exportJob;
        $user = $job->user;
        if (! $user || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $this->templates->queue(
            toEmail: $user->email,
            slug: 'data_export_failed',
            variables: [
                'user_name' => $user->first_name ?: $user->name ?: 'there',
                'business_name' => $job->business->name,
                'error_message' => $event->errorMessage,
            ],
            businessId: $job->business_id,
            userId: $user->id,
            recipientName: $user->name,
        );
    }
}
