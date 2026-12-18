<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Support\Collection;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Workspace\Models\Business;

class QueryAiGroundingDataAction
{
    /**
     * @return Collection<int, Customer>
     */
    public function customersFor(Business $business): Collection
    {
        return Customer::query()
            ->where('business_id', $business->id)
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'uuid', 'name', 'company_name', 'payment_terms_days']);
    }

    /**
     * @return Collection<int, CatalogItem>
     */
    public function activeCatalogItemsFor(Business $business): Collection
    {
        return CatalogItem::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'uuid', 'name', 'description', 'unit_price_kobo', 'tax_treatment', 'default_tax_rate', 'hsn_sac_code']);
    }
}
