<?php

namespace Modules\Notifications\Mail;

use Modules\Auth\Models\User;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\PlatformBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $code,
        public readonly string $resetUrl,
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
                'brandName' => PlatformBrand::name(),
            ],
        );
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    private function renderedTemplate(): array
    {
        return app(EmailTemplateService::class)->render('password_reset', [
            'user_name' => $this->user->name,
            'code' => $this->code,
            'reset_url' => $this->resetUrl,
        ]);
    }
}
