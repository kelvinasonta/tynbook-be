<?php

namespace Modules\Customers\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpdateCustomerAction
{
    private const TRACKED_FIELDS = [
        'name',
        'company_name',
        'email',
        'phone',
        'tin',
        'address',
        'credit_limit_kobo',
        'credit_limit_mode',
        'payment_terms_days',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, Customer $customer, User $actor, array $validated, ?string $ipAddress = null): Customer
    {
        $before = $customer->only(self::TRACKED_FIELDS);
        $oldLimit = (int) $customer->credit_limit_kobo;
        $oldMode = $customer->credit_limit_mode;

        $customer->update($validated);
        $fresh = $customer->fresh();
        $changes = AuditLogger::diff($before, $fresh->only(self::TRACKED_FIELDS), self::TRACKED_FIELDS);

        if ($changes !== []) {
            $this->audit->log($business, $actor, 'customer.updated', $fresh, [
                'name' => $fresh->name,
                'changes' => $changes,
            ], $ipAddress);
        }

        if ($oldLimit !== (int) $fresh->credit_limit_kobo || $oldMode !== $fresh->credit_limit_mode) {
            $this->audit->log($business, $actor, 'customer.credit_limit_updated', $fresh, [
                'old_credit_limit_kobo' => $oldLimit,
                'new_credit_limit_kobo' => (int) $fresh->credit_limit_kobo,
                'old_credit_limit_mode' => $oldMode,
                'new_credit_limit_mode' => $fresh->credit_limit_mode,
            ], $ipAddress);
        }

        return $fresh;
    }
}
