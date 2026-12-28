<?php

namespace Modules\Notifications\Mail;

use Modules\Workspace\Models\TeamInvitation;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\PlatformBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TeamInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly TeamInvitation $invitation,
        public readonly string $acceptUrl,
    ) {}

    public function envelope(): Envelope
    {
        $rendered = $this->renderedTemplate();

        return new Envelope(
            subject: $rendered['subject'],
        );
    }

    public function content(): Content
    {
        $rendered = $this->renderedTemplate();

        return new Content(
            view: 'emails.db-layout',
            with: [
                'emailSubject' => $rendered['subject'],
                'renderedBodyHtml' => $rendered['body_html'],
                'brandName' => $this->invitation->business?->name ?? PlatformBrand::name(),
            ],
        );
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    private function renderedTemplate(): array
    {
        $invitee = trim(($this->invitation->first_name ?? '').' '.($this->invitation->last_name ?? ''));
        if ($invitee === '') {
            $invitee = trim((string) ($this->invitation->name ?? '')) ?: $this->invitation->email;
        }

        return app(EmailTemplateService::class)->render('team_invitation', [
            'invitee_name' => $invitee,
            'inviter_name' => $this->invitation->inviter?->name ?? 'The organization owner',
            'business_name' => $this->invitation->business?->name ?? PlatformBrand::name(),
            'role_name' => $this->invitation->role ?? 'member',
            'accept_url' => $this->acceptUrl,
            'expires_at' => $this->invitation->expires_at?->format('d M Y') ?? '',
        ], $this->invitation->business_id);
    }
}
