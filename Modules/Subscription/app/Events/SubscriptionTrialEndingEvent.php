<?php

namespace Modules\Subscription\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Workspace\Models\Business;

class SubscriptionTrialEndingEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
    ) {}
}
