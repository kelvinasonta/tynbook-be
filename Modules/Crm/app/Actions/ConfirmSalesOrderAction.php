<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Inventory\Models\InventoryKitComponent;
use Modules\Crm\Models\SalesOrder;
use Modules\Auth\Models\User;
use Modules\Crm\Services\SalesOrderService;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Contracts\InventoryCostingContract;
use Modules\Workspace\Services\ModuleManager;
use Modules\Shared\Services\Money;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ConfirmSalesOrderAction
{
    public function __construct(
        private readonly SalesOrderService $salesOrders,
        private readonly ModuleManager $modules,
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
    ) {}

    public function execute(Business $business, User $actor, int $id): SalesOrder
    {
        $inventoryEnabled = $this->modules->isEnabled($business, 'inventory');
        $costing = app()->bound(InventoryCostingContract::class)
            ? app(InventoryCostingContract::class)
            : null;

        $order = DB::connection('tenant')->transaction(function () use ($id, $inventoryEnabled, $costing): SalesOrder {
            $locked = SalesOrder::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException('Only draft sales orders can be confirmed.');
            }

            $stockReserved = false;
            if ($inventoryEnabled && $costing !== null) {
                $settings = $costing->getSettings();
                if ($settings->auto_reserve_on_order_confirm) {
                    foreach ($locked->items as $item) {
                        $invItem = $this->salesOrders->resolveLockedInventoryItem($item, $locked->warehouse_id);
                        if (! $invItem) {
                            continue;
                        }

                        $warehouseId = (int) ($locked->warehouse_id ?: $invItem->warehouse_id);
                        $qty = round((float) $item->quantity, 2);

                        if ($invItem->is_kit) {
                            $components = InventoryKitComponent::where('kit_item_id', $invItem->id)->get();
                            foreach ($components as $comp) {
                                $compItem = \Modules\Inventory\Models\InventoryItem::whereKey($comp->component_item_id)->lockForUpdate()->first();
                                if (! $compItem) {
                                    continue;
                                }
                                $compQty = round($qty * (float) $comp->quantity, 2);
                                $bal = $costing->getOrCreateBalance($compItem, $warehouseId);
                                if ($settings->oversell_policy === 'block' && $bal->quantity_available < $compQty) {
                                    throw new InvalidArgumentException(
                                        "Insufficient available stock for kit component {$compItem->name} ({$compItem->sku}): available {$bal->quantity_available}, required {$compQty}."
                                    );
                                }
                                $bal->forceFill(['quantity_committed' => round((float) $bal->quantity_committed + $compQty, 2)])->save();
                            }
                        } else {
                            $bal = $costing->getOrCreateBalance($invItem, $warehouseId);
                            if ($settings->oversell_policy === 'block' && $bal->quantity_available < $qty) {
                                throw new InvalidArgumentException(
                                    "Insufficient available stock for {$invItem->name} ({$invItem->sku}): available {$bal->quantity_available}, required {$qty}."
                                );
                            }
                            $bal->forceFill([
                                'quantity_committed' => round((float) $bal->quantity_committed + $qty, 2),
                            ])->save();
                        }

                        $stockReserved = true;
                    }
                }
            }

            $locked->update([
                'status' => 'confirmed',
                'stock_reserved' => $stockReserved,
            ]);

            return $locked->fresh('items');
        });

        $this->workflows->trigger($business, 'sales_order.confirmed', [
            'entity_type' => 'sales_order',
            'entity_id' => $order->id,
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_id' => $order->customer_id,
            'amount_kobo' => $order->total_kobo,
            'amount' => Money::formatNaira((int) $order->total_kobo),
            'notify_user_id' => $order->created_by ?? $business->owner_id,
        ], $actor);

        $this->notifications->pulse($business, 'sales_order.confirmed', [
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_id' => $order->customer_id,
            'total_kobo' => $order->total_kobo,
        ]);

        return $order;
    }
}
