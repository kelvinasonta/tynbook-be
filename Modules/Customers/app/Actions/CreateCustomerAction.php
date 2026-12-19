<?php

namespace Modules\Customers\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Customers\Data\CustomerData;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\WorkflowEngineService;

class CreateCustomerAction
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
        private readonly EntitlementService $entitlements,
    ) {}

    public function execute(Business $business, User $actor, CustomerData $data): Customer
    {
        $attributes = $data->attributes;
        $customer = DB::transaction(function () use ($business, $attributes): Customer {
            /** @var Business $lockedBusiness */
            $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            if (! $this->entitlements->canCreateCustomer($lockedBusiness)) {
                abort(402, 'Starter plan is limited to 50 customers. Upgrade to Business for unlimited customers.');
            }

            return $lockedBusiness->customers()->create([
                ...$attributes,
                'customer_type' => $attributes['customer_type'] ?? 'business',
                'currency' => $attributes['currency'] ?? ($lockedBusiness->currency ?: 'NGN'),
                'credit_limit_kobo' => $attributes['credit_limit_kobo'] ?? 0,
                'credit_limit_mode' => $attributes['credit_limit_mode'] ?? null,
                'payment_terms_days' => $attributes['payment_terms_days'] ?? 14,
                'portal_enabled' => $attributes['portal_enabled'] ?? true,
            ]);
        });

        $displayName = $customer->name ?: $customer->company_name;

        $this->workflows->trigger($business, 'customer.created', [
            'entity_type' => 'customer',
            'entity_id' => $customer->id,
            'customer_name' => $displayName,
            'recipient_email' => $customer->email,
        ], $actor);

        $this->notifications->pulse($business, 'customer.created', [
            'customer_id' => $customer->id,
            'name' => $displayName,
        ]);

        return $customer;
    }
}
