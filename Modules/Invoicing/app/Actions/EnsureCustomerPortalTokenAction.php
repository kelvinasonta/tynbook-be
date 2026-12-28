<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Support\Str;
use Modules\Customers\Models\Customer;

class EnsureCustomerPortalTokenAction
{
    public function execute(Customer $customer): Customer
    {
        if (! $customer->portal_token) {
            $customer->portal_token = Str::random(40);
            $customer->portal_enabled = true;
            $customer->save();
        }

        return $customer;
    }
}
