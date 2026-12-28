<?php

namespace Modules\Crm\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Crm\Models\SalesOrder;
use Modules\Crm\Services\SalesOrderService;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryKitComponent;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Contracts\InventoryCostingContract;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\ModuleManager;

class CancelSalesOrderAction
{
    public function __construct(
        private readonly SalesOrderService $salesOrders,
        private readonly ModuleManager $modules,
        private readonly AuditLogger $audit,
        private readonly InAppNotificationService $notifications,
    ) {}

    public function execute(Business $business, User $actor, int $id, ?string $ipAddress = null): SalesOrder
    {
        $inventoryEnabled = $this->modules->isEnabled($business, 'inventory');
        $costing = app()->bound(InventoryCostingContract::class)
            ? app(InventoryCostingContract::class)
            : null;

        $order = DB::connection('tenant')->transaction(function () use ($id, $inventoryEnabled, $costing): SalesOrder {
            $locked = SalesOrder::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                throw new InvalidArgumentException('This sales order has already been cancelled.');
            }

            if ($locked->status === 'fulfilled') {
                throw new InvalidArgumentException('Fulfilled sales orders cannot be cancelled.');
            }

            if ($locked->invoice_id !== null) {
                throw new InvalidArgumentException('Sales orders already converted to an invoice cannot be cancelled.');
            }

            if (
                $inventoryEnabled
                && $costing !== null
                && $locked->stock_reserved
                && class_exists(InventoryItem::class)
            ) {
                foreach ($locked->items as $item) {
                    $invItem = $this->salesOrders->resolveLockedInventoryItem($item, $locked->warehouse_id);
                    if (! $invItem) {
                        continue;
                    }

                    $warehouseId = (int) ($locked->warehouse_id ?: $invItem->warehouse_id);
                    $qty = round((float) $item->quantity, 2);

                    if ($invItem->is_kit && class_exists(InventoryKitComponent::class)) {
                        $components = InventoryKitComponent::where('kit_item_id', $invItem->id)->get();
                        foreach ($components as $comp) {
                            $compItem = InventoryItem::whereKey($comp->component_item_id)->lockForUpdate()->first();
                            if (! $compItem) {
                                continue;
                            }
                            $compQty = round($qty * (float) $comp->quantity, 2);
                            $bal = $costing->getOrCreateBalance($compItem, $warehouseId);
                            $bal->forceFill([
                                'quantity_committed' => max(0.0, round((float) $bal->quantity_committed - $compQty, 2)),
                            ])->save();
                        }
                    } else {
                        $bal = $costing->getOrCreateBalance($invItem, $warehouseId);
                        $bal->forceFill([
                            'quantity_committed' => max(0.0, round((float) $bal->quantity_committed - $qty, 2)),
                        ])->save();
                    }
                }
            }

            $locked->update([
                'status' => 'cancelled',
                'stock_reserved' => false,
            ]);

            return $locked->fresh('items');
        });

        $this->audit->log($business, $actor, 'sales_order.cancelled', $order, [
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
        ], $ipAddress);

        $this->notifications->pulse($business, 'sales_order.cancelled', [
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_id' => $order->customer_id,
        ]);

        return $order;
    }
}
