<?php

namespace Modules\Customers\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Workspace\Services\WorkflowEngineService;

class CreateCustomerAction
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated): Customer
    {
        $customer = $business->customers()->create([
            ...$validated,
            'customer_type' => $validated['customer_type'] ?? 'business',
            'currency' => $validated['currency'] ?? ($business->currency ?: 'NGN'),
            'credit_limit_kobo' => $validated['credit_limit_kobo'] ?? 0,
            'credit_limit_mode' => $validated['credit_limit_mode'] ?? null,
            'payment_terms_days' => $validated['payment_terms_days'] ?? 14,
            'portal_enabled' => $validated['portal_enabled'] ?? true,
        ]);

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
