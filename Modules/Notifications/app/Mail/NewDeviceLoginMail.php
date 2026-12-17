<?php

namespace Modules\Notifications\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;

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
            subject: 'New sign-in detected on your ' . config('app.name', 'TynBook') . ' account',
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->buildHtml(),
        );
    }

    private function buildHtml(): string
    {
        $name = e($this->user->first_name ?: $this->user->name ?: 'there');
        $device = e($this->deviceLabel);
        $ip = e($this->ipAddress);
        $at = e($this->loggedInAt);
        $url = e($this->securityUrl);

        return <<<HTML
<div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto; padding: 24px; color: #101828;">
  <h2 style="margin: 0 0 12px; color: #062C1C;">New device sign-in</h2>
  <p style="margin: 0 0 16px; line-height: 1.6;">Hi {$name},</p>
  <p style="margin: 0 0 16px; line-height: 1.6;">We noticed a sign-in to your account from a new device or IP address:</p>
  <div style="margin: 16px 0; padding: 14px 16px; background: #F9FAFB; border: 1px solid #EAECF0; border-radius: 10px; font-size: 14px; line-height: 1.7;">
    <div><strong>Device:</strong> {$device}</div>
    <div><strong>IP Address:</strong> {$ip}</div>
    <div><strong>Time:</strong> {$at}</div>
  </div>
  <p style="margin: 0 0 16px; line-height: 1.6;">If this was you, no action is needed. If you do not recognize this sign-in, <a href="{$url}" style="color: #0B5D38; font-weight: 600;">reset your password immediately</a> and sign out of all other sessions.</p>
</div>
HTML;
    }
}
