<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\InventoryLot;
use Modules\Shared\Models\Tenant\StockMovement;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Support\Facades\DB;

class AdjustStockAction
{
    public function __construct(
        private readonly InventoryCostingService $costing,
        private readonly InAppNotificationService $notifications,
        private readonly WorkflowEngineService $workflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{error: string|null, item: InventoryItem|null, movement: StockMovement|null, low_stock_triggered: bool}
     */
    public function execute(Business $business, User $actor, int $itemId, array $validated, ?string $ipAddress = null): array
    {
        $delta = round((float) $validated['quantity_delta'], 2);
        if ($delta == 0.0) {
            return [
                'error' => 'Stock adjustment quantity_delta cannot be zero.',
                'item' => null,
                'movement' => null,
                'low_stock_triggered' => false,
            ];
        }

        $allowNegative = (bool) ($validated['allow_negative'] ?? false);

        try {
            $result = DB::connection('tenant')->transaction(function () use ($itemId, $delta, $allowNegative, $validated, $actor): array {
                $item = InventoryItem::whereKey($itemId)->lockForUpdate()->first();
                if (! $item) {
                    abort(404, 'Inventory item not found.');
                }

                $warehouseId = (int) ($validated['warehouse_id'] ?? $item->warehouse_id);
                $binId = isset($validated['bin_id']) ? (int) $validated['bin_id'] : null;
                $reasonCode = $validated['reason_code'] ?? ($delta > 0 ? 'found' : 'shrinkage');
                $reason = $validated['reason'] ?? 'Manual stock adjustment';
                $movementType = $validated['movement_type'] ?? 'adjustment';
                $unitCostKobo = (int) ($validated['unit_cost_kobo'] ?? $item->unit_cost_kobo);

                $lotId = null;
                if (! empty($validated['lot_number'])) {
                    $lot = InventoryLot::firstOrCreate(
                        [
                            'inventory_item_id' => $item->id,
                            'warehouse_id' => $warehouseId,
                            'lot_number' => trim((string) $validated['lot_number']),
                        ],
                        [
                            'bin_id' => $binId,
                            'quantity_on_hand' => 0,
                            'quantity_committed' => 0,
                            'expires_at' => $validated['expires_at'] ?? null,
                            'unit_cost_kobo' => $unitCostKobo,
                        ]
                    );
                    $nextLotQty = round((float) $lot->quantity_on_hand + $delta, 2);
                    if ($nextLotQty < 0 && ! $allowNegative) {
                        throw new \InvalidArgumentException('Insufficient lot stock on hand. Adjustment would result in negative lot inventory.');
                    }
                    $lot->forceFill([
                        'quantity_on_hand' => max(0, $nextLotQty),
                    ])->save();
                    $lotId = $lot->id;
                }

                if ($delta > 0) {
                    $res = $this->costing->recordInbound(
                        item: $item,
                        warehouseId: $warehouseId,
                        qty: $delta,
                        baseUnitCostKobo: $unitCostKobo,
                        landedCostPerUnitKobo: 0,
                        movementType: $movementType,
                        reasonCode: $reasonCode,
                        reason: $reason,
                        referenceType: $validated['reference_type'] ?? null,
                        referenceId: $validated['reference_id'] ?? null,
                        userId: $actor->id,
                        binId: $binId,
                        lotId: $lotId,
                    );
                } else {
                    $res = $this->costing->recordOutbound(
                        item: $item,
                        warehouseId: $warehouseId,
                        qty: abs($delta),
                        movementType: $movementType,
                        reasonCode: $reasonCode,
                        reason: $reason,
                        referenceType: $validated['reference_type'] ?? null,
                        referenceId: $validated['reference_id'] ?? null,
                        userId: $actor->id,
                        binId: $binId,
                        lotId: $lotId,
                        releaseCommitted: false,
                        allowNegative: $allowNegative,
                    );
                }

                return [
                    'error' => null,
                    'item' => $item->fresh(['warehouse:id,name,code', 'balances.warehouse:id,name,code']),
                    'movement' => $res['movement'],
                ];
            });
        } catch (\InvalidArgumentException $e) {
            return [
                'error' => str_contains($e->getMessage(), 'lot stock')
                    ? $e->getMessage()
                    : 'Insufficient stock on hand. Adjustment would result in negative inventory.',
                'item' => null,
                'movement' => null,
                'low_stock_triggered' => false,
            ];
        }

        if ($result['error'] !== null) {
            return [
                'error' => $result['error'],
                'item' => $result['item'],
                'movement' => null,
                'low_stock_triggered' => false,
            ];
        }

        /** @var InventoryItem $item */
        $item = $result['item'];
        /** @var StockMovement $movement */
        $movement = $result['movement'];

        $lowStockTriggered = (float) $item->quantity_on_hand <= (float) $item->reorder_level;

        $this->audit->log($business, $actor, 'inventory.stock_adjusted', $item, [
            'sku' => $item->sku,
            'quantity_delta' => $delta,
            'balance_after' => $item->quantity_on_hand,
            'low_stock_triggered' => $lowStockTriggered,
        ], $ipAddress);

        $this->notifications->pulse($business, 'inventory.stock_adjusted', [
            'item_id' => $item->id,
            'sku' => $item->sku,
            'quantity_on_hand' => $item->quantity_on_hand,
            'quantity_delta' => $delta,
        ]);

        if ($lowStockTriggered) {
            $targetUserId = $item->responsible_user_id ?? $business->owner_id;

            $this->notifications->notify(
                $business,
                'inventory.low_stock',
                "Low Stock Alert: {$item->name}",
                "SKU {$item->sku} dropped to {$item->quantity_on_hand} {$item->unit} (reorder threshold: {$item->reorder_level}).",
                $targetUserId,
                $actor->id,
                'critical',
                '/inventory',
                'InventoryItem',
                $item->id,
                [
                    'sku' => $item->sku,
                    'quantity_on_hand' => $item->quantity_on_hand,
                    'reorder_level' => $item->reorder_level,
                ]
            );

            $this->workflows->trigger($business, 'inventory.low_stock', [
                'item_id' => $item->id,
                'item_name' => $item->name,
                'sku' => $item->sku,
                'quantity' => $item->quantity_on_hand,
                'reorder_level' => $item->reorder_level,
                'warehouse_id' => $item->warehouse_id,
                'notify_user_id' => $targetUserId,
                'entity_type' => 'InventoryItem',
                'entity_id' => $item->id,
            ], $actor);
        }

        return [
            'error' => null,
            'item' => $item,
            'movement' => $movement,
            'low_stock_triggered' => $lowStockTriggered,
        ];
    }
}
