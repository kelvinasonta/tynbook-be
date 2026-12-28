<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Inventory\Models\DeliveryNote;
use Modules\Inventory\Models\DeliveryNoteItem;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryKitComponent;
use Modules\Crm\Models\SalesOrder;
use Modules\Auth\Models\User;
use Modules\Crm\Services\SalesOrderService;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Contracts\InventoryCostingContract;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FulfilSalesOrderAction
{
    public function __construct(
        private readonly SalesOrderService $salesOrders,
        private readonly ModuleManager $modules,
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
    ) {}

    /**
     * @return array{order: SalesOrder, low_stock_items: list<InventoryItem>}
     */
    public function execute(Business $business, User $actor, int $id): array
    {
        $costing = app()->bound(InventoryCostingContract::class)
            ? app(InventoryCostingContract::class)
            : null;
        $inventoryEnabled = $this->modules->isEnabled($business, 'inventory') && $costing !== null;
        $userId = $actor->id;

        $result = DB::connection('tenant')->transaction(function () use ($id, $inventoryEnabled, $userId, $costing): array {
            $order = SalesOrder::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, ['confirmed', 'processing'], true)) {
                throw new InvalidArgumentException('Only confirmed or processing sales orders can be fulfilled.');
            }

            $lowStockItems = [];
            $stockDeducted = (bool) $order->stock_deducted;

            if ($inventoryEnabled && ! $order->stock_deducted) {
                $dnSeq = DeliveryNote::count() + 1;
                $dnNumber = sprintf('DN-%s-%04d', now()->format('Ymd'), $dnSeq);
                while (DeliveryNote::where('delivery_number', $dnNumber)->exists()) {
                    $dnSeq++;
                    $dnNumber = sprintf('DN-%s-%04d', now()->format('Ymd'), $dnSeq);
                }
                $deliveryNote = null;

                foreach ($order->items as $item) {
                    $invItem = $this->salesOrders->resolveLockedInventoryItem($item, $order->warehouse_id);
                    if (! $invItem) {
                        continue;
                    }

                    $warehouseId = (int) ($order->warehouse_id ?: $invItem->warehouse_id);
                    $qty = round((float) $item->quantity, 2);

                    if (! $deliveryNote) {
                        $deliveryNote = DeliveryNote::create([
                            'delivery_number' => $dnNumber,
                            'sales_order_id' => $order->id,
                            'warehouse_id' => $warehouseId,
                            'status' => 'shipped',
                            'picked_at' => now(),
                            'packed_at' => now(),
                            'shipped_at' => now(),
                            'created_by' => $userId,
                        ]);
                    }

                    $cogsKobo = 0;
                    if ($invItem->is_kit) {
                        $components = InventoryKitComponent::where('kit_item_id', $invItem->id)->get();
                        foreach ($components as $comp) {
                            $compItem = InventoryItem::whereKey($comp->component_item_id)->lockForUpdate()->first();
                            if (! $compItem) {
                                continue;
                            }
                            $compQty = round($qty * (float) $comp->quantity, 2);
                            $out = $costing->recordOutbound(
                                item: $compItem,
                                warehouseId: $warehouseId,
                                qty: $compQty,
                                movementType: 'sales_fulfilment',
                                reasonCode: 'sales_fulfilment',
                                reason: "Fulfilled kit {$invItem->sku} on sales order {$order->order_number}",
                                referenceType: 'sales_order',
                                referenceId: $order->id,
                                userId: $userId,
                                releaseCommitted: (bool) $order->stock_reserved,
                            );
                            $cogsKobo += $out['total_cost_kobo'];
                            if ((float) $compItem->fresh()->quantity_on_hand <= (float) $compItem->reorder_level) {
                                $lowStockItems[] = $compItem->fresh();
                            }
                        }
                    } else {
                        $bal = $costing->getOrCreateBalance($invItem, $warehouseId);
                        if ((float) $bal->quantity_on_hand < $qty) {
                            throw new InvalidArgumentException(
                                "Insufficient stock for {$invItem->name} ({$invItem->sku}): available {$bal->quantity_on_hand}, required {$qty}."
                            );
                        }

                        $out = $costing->recordOutbound(
                            item: $invItem,
                            warehouseId: $warehouseId,
                            qty: $qty,
                            movementType: 'sales_fulfilment',
                            reasonCode: 'sales_fulfilment',
                            reason: "Fulfilled sales order {$order->order_number}",
                            referenceType: 'sales_order',
                            referenceId: $order->id,
                            userId: $userId,
                            releaseCommitted: (bool) $order->stock_reserved,
                        );
                        $cogsKobo = $out['total_cost_kobo'];

                        if ((float) $invItem->fresh()->quantity_on_hand <= (float) $invItem->reorder_level) {
                            $lowStockItems[] = $invItem->fresh();
                        }
                    }

                    DeliveryNoteItem::create([
                        'delivery_note_id' => $deliveryNote->id,
                        'inventory_item_id' => $invItem->id,
                        'quantity' => $qty,
                        'cogs_kobo' => $cogsKobo,
                    ]);
                }

                $stockDeducted = true;
            }

            $order->update([
                'status' => 'fulfilled',
                'stock_deducted' => $stockDeducted,
                'stock_reserved' => false,
            ]);

            return [
                'order' => $order->fresh('items'),
                'low_stock_items' => $lowStockItems,
            ];
        });

        /** @var SalesOrder $order */
        $order = $result['order'];
        /** @var list<InventoryItem> $lowStockItems */
        $lowStockItems = $result['low_stock_items'];

        foreach ($lowStockItems as $invItem) {
            $this->workflows->trigger($business, 'inventory.low_stock', [
                'entity_type' => 'inventory_item',
                'entity_id' => $invItem->id,
                'inventory_item_id' => $invItem->id,
                'item_name' => $invItem->name,
                'sku' => $invItem->sku,
                'quantity' => (float) $invItem->quantity_on_hand,
                'reorder_level' => (float) $invItem->reorder_level,
                'warehouse_id' => $invItem->warehouse_id,
                'sales_order_id' => $order->id,
                'notify_user_id' => $invItem->responsible_user_id ?? $business->owner_id,
            ], $actor);

            $this->notifications->notify(
                $business,
                'inventory.low_stock',
                "Low Stock Alert: {$invItem->name}",
                "SKU {$invItem->sku} dropped to {$invItem->quantity_on_hand} {$invItem->unit} (reorder threshold: {$invItem->reorder_level}).",
                $invItem->responsible_user_id ?? $business->owner_id,
                $userId,
                'warning',
                '/inventory',
                'inventory_item',
                $invItem->id,
                [
                    'inventory_item_id' => $invItem->id,
                    'sku' => $invItem->sku,
                    'quantity_on_hand' => (float) $invItem->quantity_on_hand,
                    'reorder_level' => (float) $invItem->reorder_level,
                ]
            );

            $this->notifications->pulse($business, 'inventory.low_stock', [
                'inventory_item_id' => $invItem->id,
                'sku' => $invItem->sku,
                'name' => $invItem->name,
                'quantity_on_hand' => (float) $invItem->quantity_on_hand,
                'reorder_level' => (float) $invItem->reorder_level,
            ]);
        }

        $this->notifications->pulse($business, 'sales_order.fulfilled', [
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
            'stock_deducted' => (bool) $order->stock_deducted,
        ]);

        return $result;
    }
}
