<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteCatalogItemAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Business $business, CatalogItem $catalogItem, User $actor, ?string $ipAddress = null): void
    {
        $name = $catalogItem->name;
        $catalogItem->delete();

        $this->audit->log($business, $actor, 'catalog.item_deleted', null, [
            'name' => $name,
        ], $ipAddress);
    }
}
