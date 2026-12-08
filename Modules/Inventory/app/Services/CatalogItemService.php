<?php

namespace Modules\Inventory\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Illuminate\Database\Eloquent\Collection;

class CatalogItemService
{
    /**
     * @return Collection<int, CatalogItem>
     */
    public function listForBusiness(Business $business, bool $activeOnly = false, ?string $type = null, string $search = ''): Collection
    {
        $search = trim($search);

        return CatalogItem::where('business_id', $business->id)
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->when($type && in_array($type, [CatalogItem::TYPE_PRODUCT, CatalogItem::TYPE_SERVICE], true), fn ($q) => $q->where('type', $type))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }
}
