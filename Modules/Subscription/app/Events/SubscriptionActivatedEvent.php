<?php

namespace Modules\Subscription\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;

class SubscriptionActivatedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly SubscriptionPayment $payment,
    ) {}
}
