<?php

namespace Modules\Notifications\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\PlatformBrand;

class NewDeviceLoginMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $deviceLabel,
        public readonly string $ipAddress,
        public readonly string $loggedInAt,
        public readonly string $securityUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->renderedTemplate()['subject'],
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
                'brandName' => PlatformBrand::name(),
            ],
        );
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    private function renderedTemplate(): array
    {
        return app(EmailTemplateService::class)->render('new_device_login', [
            'user_name' => $this->user->first_name ?: $this->user->name ?: 'there',
            'device_label' => $this->deviceLabel,
            'ip_address' => $this->ipAddress,
            'logged_in_at' => $this->loggedInAt,
            'security_url' => $this->securityUrl,
        ]);
    }
}
