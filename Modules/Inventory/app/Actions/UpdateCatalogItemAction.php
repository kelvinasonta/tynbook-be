<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpdateCatalogItemAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, CatalogItem $catalogItem, User $actor, array $validated, ?string $ipAddress = null): CatalogItem
    {
        $catalogItem->update($validated);

        $this->audit->log($business, $actor, 'catalog.item_updated', $catalogItem, [
            'name' => $catalogItem->name,
        ], $ipAddress);

        return $catalogItem->fresh();
    }
}
