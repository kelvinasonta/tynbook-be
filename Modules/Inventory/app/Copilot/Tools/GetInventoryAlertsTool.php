<?php

namespace Modules\Inventory\Copilot\Tools;

use Illuminate\Support\Facades\Schema;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\PurchaseOrder;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class GetInventoryAlertsTool implements CopilotReadTool
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    public function name(): string
    {
        return 'get_inventory_alerts';
    }

    public function description(): string
    {
        return 'Fetch low-stock items, out-of-stock SKUs, and open purchase orders.';
    }

    public function requiredPermissions(): array
    {
        return ['inventory.view'];
    }

    public function requiredModule(): ?string
    {
        return 'inventory';
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        return $this->tenancy->runForBusiness($ctx->business, function (): array {
            $lowStock = [];
            $openPoCount = 0;

            if (Schema::connection('tenant')->hasTable('inventory_items')) {
                $lowStock = InventoryItem::query()
                    ->whereColumn('quantity_on_hand', '<=', 'reorder_level')
                    ->orderBy('quantity_on_hand')
                    ->limit(10)
                    ->get(['id', 'sku', 'name', 'quantity_on_hand', 'reorder_level'])
                    ->map(fn (InventoryItem $item): array => [
                        'sku' => $item->sku,
                        'name' => $item->name,
                        'quantity_on_hand' => (float) $item->quantity_on_hand,
                        'reorder_level' => (float) $item->reorder_level,
                    ])
                    ->all();
            }

            if (Schema::connection('tenant')->hasTable('purchase_orders')) {
                $openPoCount = PurchaseOrder::whereNotIn('status', ['received', 'cancelled', 'closed'])->count();
            }

            return [
                'low_stock_count' => count($lowStock),
                'low_stock_items' => $lowStock,
                'open_purchase_orders_count' => $openPoCount,
            ];
        });
    }
}
