<?php

namespace Modules\Shared\Contracts;

use Illuminate\Http\JsonResponse;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Workspace\Models\Business;

interface InvoiceCreatorContract
{
    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|JsonResponse
     */
    public function execute(
        Business $business,
        Customer $customer,
        User $actor,
        array $validated,
        bool $isQuote,
        ?string $ipAddress = null,
    ): array|JsonResponse;
}
