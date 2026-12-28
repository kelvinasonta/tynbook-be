<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Subscription\Events\SubscriptionActivatedEvent;
use Modules\Subscription\Events\SubscriptionCancelledEvent;
use Modules\Subscription\Events\SubscriptionDowngradedEvent;
use Modules\Subscription\Events\SubscriptionPaymentFailedEvent;
use Modules\Subscription\Events\SubscriptionTrialEndingEvent;
use Modules\Subscription\Services\SubscriptionEmailService;

class SendSubscriptionLifecycleEmailListener implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(
        private readonly SubscriptionEmailService $subscriptionEmails,
    ) {}

    public function handleActivated(SubscriptionActivatedEvent $event): void
    {
        $this->subscriptionEmails->sendActivated($event->business, $event->payment);
    }

    public function handlePaymentFailed(SubscriptionPaymentFailedEvent $event): void
    {
        $this->subscriptionEmails->sendPaymentFailed($event->business, $event->amountKobo);
    }

    public function handleCancelled(SubscriptionCancelledEvent $event): void
    {
        $this->subscriptionEmails->sendCancelled($event->business, $event->previousPlan);
    }

    public function handleDowngraded(SubscriptionDowngradedEvent $event): void
    {
        $this->subscriptionEmails->sendDowngraded($event->business, $event->oldPlan, $event->newPlan);
    }

    public function handleTrialEnding(SubscriptionTrialEndingEvent $event): void
    {
        $this->subscriptionEmails->sendTrialEnding($event->business);
    }
}
