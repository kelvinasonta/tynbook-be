<?php

namespace Modules\Subscription\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;

class GetBillingOverviewAction
{
    /**
     * @return Collection<int, SubscriptionPayment>
     */
    public function execute(Business $business): Collection
    {
        return $business->subscriptionPayments()
            ->select([
                'id',
                'uuid',
                'business_id',
                'user_id',
                'plan',
                'billing_period',
                'amount_kobo',
                'reference',
                'invoice_code',
                'provider',
                'status',
                'failure_reason',
                'authorization_url',
                'paid_at',
                'created_at',
                'updated_at',
            ])
            ->latest()
            ->limit(20)
            ->get();
    }
}
