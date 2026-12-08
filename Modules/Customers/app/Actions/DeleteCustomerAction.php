<?php

namespace Modules\Customers\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use InvalidArgumentException;

class DeleteCustomerAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Business $business, Customer $customer, User $actor, ?string $ipAddress = null): void
    {
        if ($customer->invoices()->exists()) {
            throw new InvalidArgumentException('Cannot delete a customer with existing invoices.');
        }

        $snapshot = $customer->only(['id', 'name', 'company_name', 'email', 'phone', 'tin']);
        $customer->delete();

        $this->audit->log($business, $actor, 'customer.deleted', null, [
            'deleted_customer_id' => $snapshot['id'],
            'deleted_customer' => $snapshot,
        ], $ipAddress);
    }
}
