<?php

namespace Modules\Subscription\Services;

use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\Money;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;

class SubscriptionEmailService
{
    public function __construct(
        private readonly EmailTemplateService $templates,
    ) {}

    public function sendActivated(Business $business, SubscriptionPayment $payment): void
    {
        $owner = $business->owner;
        if (! $owner || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $this->templates->queue(
            toEmail: $owner->email,
            slug: 'subscription_renewal',
            variables: [
                'customer_name' => $owner->first_name ?: $owner->name ?: 'there',
                'business_name' => $business->name,
                'plan_name' => ucfirst((string) $payment->plan),
                'amount' => Money::formatCurrency((int) $payment->amount_kobo, $business->currency ?? 'NGN'),
                'renewal_date' => $business->plan_renews_at?->format('d M Y') ?? '—',
            ],
            businessId: $business->id,
            userId: $owner->id,
            recipientName: $owner->name,
        );
    }

    public function sendPaymentFailed(Business $business, ?int $amountKobo = null): void
    {
        $owner = $business->owner;
        if (! $owner || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $owner->email,
            slug: 'subscription_payment_failed',
            variables: [
                'customer_name' => $owner->first_name ?: $owner->name ?: 'there',
                'business_name' => $business->name,
                'plan_name' => ucfirst((string) ($business->plan ?? 'starter')),
                'amount' => $amountKobo !== null
                    ? Money::formatCurrency($amountKobo, $business->currency ?? 'NGN')
                    : 'Scheduled renewal',
                'grace_until' => $business->grace_ends_at?->format('d M Y') ?? 'immediately',
                'billing_url' => "{$frontendBase}/org/{$business->uuid}/billing",
            ],
            businessId: $business->id,
            userId: $owner->id,
            recipientName: $owner->name,
        );
    }

    public function sendCancelled(Business $business, string $previousPlan): void
    {
        $owner = $business->owner;
        if (! $owner || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $owner->email,
            slug: 'subscription_cancelled',
            variables: [
                'customer_name' => $owner->first_name ?: $owner->name ?: 'there',
                'business_name' => $business->name,
                'plan_name' => ucfirst($previousPlan),
                'ends_at' => $business->plan_renews_at?->format('d M Y') ?? 'immediately',
                'billing_url' => "{$frontendBase}/org/{$business->uuid}/billing",
            ],
            businessId: $business->id,
            userId: $owner->id,
            recipientName: $owner->name,
        );
    }

    public function sendDowngraded(Business $business, string $oldPlan, string $newPlan): void
    {
        $owner = $business->owner;
        if (! $owner || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $owner->email,
            slug: 'subscription_downgraded',
            variables: [
                'customer_name' => $owner->first_name ?: $owner->name ?: 'there',
                'business_name' => $business->name,
                'old_plan' => ucfirst($oldPlan),
                'new_plan' => ucfirst($newPlan),
                'billing_url' => "{$frontendBase}/org/{$business->uuid}/billing",
            ],
            businessId: $business->id,
            userId: $owner->id,
            recipientName: $owner->name,
        );
    }

    public function sendTrialEnding(Business $business): void
    {
        $owner = $business->owner;
        if (! $owner || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $owner->email,
            slug: 'subscription_trial_ending',
            variables: [
                'customer_name' => $owner->first_name ?: $owner->name ?: 'there',
                'business_name' => $business->name,
                'plan_name' => ucfirst((string) ($business->plan ?? 'growth')),
                'trial_ends_at' => $business->trial_ends_at?->format('d M Y') ?? 'soon',
                'billing_url' => "{$frontendBase}/org/{$business->uuid}/billing",
            ],
            businessId: $business->id,
            userId: $owner->id,
            recipientName: $owner->name,
        );
    }
}
