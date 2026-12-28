<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Auth\Events\AccountStatusChangedEvent;
use Modules\Auth\Events\EmailVerifiedEvent;
use Modules\Auth\Events\TwoFactorChangedEvent;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\PlatformBrand;

class SendAuthLifecycleEmailListener implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(
        private readonly EmailTemplateService $templates,
    ) {}

    public function handleEmailVerified(EmailVerifiedEvent $event): void
    {
        $user = $event->user;
        if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $user->email,
            slug: 'welcome_user',
            variables: [
                'user_name' => $user->first_name ?: $user->name ?: 'there',
                'dashboard_url' => "{$frontendBase}/dashboard",
            ],
            userId: $user->id,
            recipientName: $user->name,
        );
    }

    public function handleTwoFactorChanged(TwoFactorChangedEvent $event): void
    {
        $user = $event->user;
        if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $user->email,
            slug: 'two_factor_changed',
            variables: [
                'user_name' => $user->first_name ?: $user->name ?: 'there',
                'status_label' => $event->statusLabel,
                'changed_at' => now()->utc()->format('M j, Y \a\t H:i \U\T\C'),
                'ip_address' => $event->ipAddress ?: 'unknown',
                'security_url' => "{$frontendBase}/forgot-password",
            ],
            userId: $user->id,
            recipientName: $user->name,
        );
    }

    public function handleAccountStatusChanged(AccountStatusChangedEvent $event): void
    {
        $user = $event->user;
        if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $this->templates->queue(
            toEmail: $user->email,
            slug: 'account_status_changed',
            variables: [
                'user_name' => $user->first_name ?: $user->name ?: 'there',
                'status_label' => $event->suspended ? 'suspended' : 'reactivated',
                'reason' => $event->suspended
                    ? 'Your account access has been temporarily restricted by a platform administrator.'
                    : 'Your account access has been restored. You can sign in again.',
                'support_email' => (string) config('mail.from.address', PlatformBrand::supportEmail()),
            ],
            userId: $user->id,
            recipientName: $user->name,
        );
    }
}
