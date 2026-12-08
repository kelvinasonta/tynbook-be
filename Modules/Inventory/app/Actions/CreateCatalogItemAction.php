<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class CreateCatalogItemAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): CatalogItem
    {
        $item = $business->catalogItems()->create([
            ...$validated,
            'unit' => $validated['unit'] ?? 'unit',
            'tax_treatment' => $validated['tax_treatment'] ?? 'taxable',
            'is_active' => $validated['is_active'] ?? true,
        ]);

        $this->audit->log($business, $actor, 'catalog.item_created', $item, [
            'name' => $item->name,
            'type' => $item->type,
            'unit_price_kobo' => $item->unit_price_kobo,
        ], $ipAddress);

        return $item;
    }
}
