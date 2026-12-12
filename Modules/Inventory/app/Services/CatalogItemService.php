<?php

namespace Modules\Inventory\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Shared\Support\SecurityHelpers;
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
                $escaped = SecurityHelpers::escapeLike(mb_strtolower($search, 'UTF-8'), '!');
                $pattern = "%{$escaped}%";
                $q->where(function ($sub) use ($pattern) {
                    $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(sku) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }
}
