<?php

namespace Modules\Inventory\Services;

use Modules\Inventory\Models\InventoryBalance;
use Modules\Inventory\Models\InventoryCostLayer;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventorySetting;
use Modules\Inventory\Models\StockMovement;
use Modules\Shared\Contracts\InventoryCostingContract;

class InventoryCostingService implements InventoryCostingContract
{
    public function getSettings(): InventorySetting
    {
        $setting = InventorySetting::query()->first();
        if (! $setting) {
            $setting = InventorySetting::create([
                'default_costing_method' => 'wac',
                'oversell_policy' => 'block',
                'require_po_approval' => false,
                'auto_reserve_on_order_confirm' => true,
            ]);
        }

        return $setting;
    }

    public function effectiveCostingMethod(InventoryItem $item): string
    {
        if (in_array($item->costing_method, ['wac', 'fifo'], true)) {
            return $item->costing_method;
        }

        return $this->getSettings()->default_costing_method ?: 'wac';
    }

    public function getOrCreateBalance(mixed $item, int $warehouseId, ?int $binId = null): InventoryBalance
    {
        if (! $item instanceof InventoryItem) {
            throw new \InvalidArgumentException('Expected InventoryItem instance.');
        }
        $query = InventoryBalance::query()
            ->where('inventory_item_id', $item->id)
            ->where('warehouse_id', $warehouseId);

        if ($binId !== null) {
            $query->where('bin_id', $binId);
        } else {
            $query->whereNull('bin_id');
        }

        $balance = $query->lockForUpdate()->first();

        if ($balance) {
            return $balance;
        }

        // Seed legacy single-warehouse stock into the primary balance if no balances exist yet
        $hasAnyBalance = InventoryBalance::where('inventory_item_id', $item->id)->exists();
        $initialQty = (! $hasAnyBalance && $binId === null && (int) $item->warehouse_id === $warehouseId)
            ? round((float) $item->quantity_on_hand, 2)
            : 0.0;

        $balance = InventoryBalance::create([
            'inventory_item_id' => $item->id,
            'warehouse_id' => $warehouseId,
            'bin_id' => $binId,
            'quantity_on_hand' => $initialQty,
            'quantity_committed' => 0,
            'quantity_incoming' => 0,
            'reorder_point' => $item->reorder_level,
            'safety_stock' => $item->safety_stock ?? 0,
            'average_cost_kobo' => (int) $item->unit_cost_kobo,
        ]);

        if ($initialQty > 0) {
            InventoryCostLayer::create([
                'inventory_item_id' => $item->id,
                'warehouse_id' => $warehouseId,
                'source_type' => 'opening_balance',
                'source_id' => $item->id,
                'quantity_initial' => $initialQty,
                'quantity_remaining' => $initialQty,
                'unit_cost_kobo' => (int) $item->unit_cost_kobo,
                'landed_cost_per_unit_kobo' => 0,
                'received_at' => now(),
            ]);
        }

        return $balance;
    }

    public function syncItemAggregateOnHand(InventoryItem $item): float
    {
        $total = round((float) InventoryBalance::where('inventory_item_id', $item->id)->sum('quantity_on_hand'), 2);
        $item->forceFill(['quantity_on_hand' => $total])->save();

        return $total;
    }

    /**
     * Record inbound stock receipt with WAC & FIFO layer creation.
     *
     * @return array{balance: InventoryBalance, movement: StockMovement}
     */
    public function recordInbound(
        InventoryItem $item,
        int $warehouseId,
        float $qty,
        int $baseUnitCostKobo,
        int $landedCostPerUnitKobo,
        string $movementType,
        string $reasonCode,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?int $binId = null,
        ?int $lotId = null,
    ): array {
        $qty = round($qty, 2);
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Inbound quantity must be greater than zero.');
        }

        $balance = $this->getOrCreateBalance($item, $warehouseId, $binId);

        $actualOldQty = (float) $balance->quantity_on_hand;
        $wacBaseQty = max(0.0, $actualOldQty);
        $oldAvgCost = (int) ($balance->average_cost_kobo ?: $item->unit_cost_kobo);
        $effectiveUnitCost = $baseUnitCostKobo + $landedCostPerUnitKobo;

        $newQty = round($actualOldQty + $qty, 2);
        $wacDenom = round($wacBaseQty + $qty, 2);
        $newAvgCost = $wacDenom > 0
            ? (int) round((($wacBaseQty * $oldAvgCost) + ($qty * $effectiveUnitCost)) / $wacDenom)
            : $effectiveUnitCost;

        $balance->forceFill([
            'quantity_on_hand' => $newQty,
            'average_cost_kobo' => $newAvgCost,
        ])->save();

        InventoryCostLayer::create([
            'inventory_item_id' => $item->id,
            'warehouse_id' => $warehouseId,
            'source_type' => $referenceType ?? $movementType,
            'source_id' => $referenceId,
            'quantity_initial' => $qty,
            'quantity_remaining' => $qty,
            'unit_cost_kobo' => $baseUnitCostKobo,
            'landed_cost_per_unit_kobo' => $landedCostPerUnitKobo,
            'received_at' => now(),
        ]);

        if ($this->effectiveCostingMethod($item) === 'wac') {
            $item->forceFill(['unit_cost_kobo' => $newAvgCost])->save();
        }
        $this->syncItemAggregateOnHand($item);

        $totalCostKobo = (int) round($qty * $effectiveUnitCost);

        $movement = StockMovement::create([
            'inventory_item_id' => $item->id,
            'warehouse_id' => $warehouseId,
            'bin_id' => $binId,
            'lot_id' => $lotId,
            'movement_type' => $movementType,
            'quantity_delta' => $qty,
            'balance_after' => $newQty,
            'unit_cost_kobo' => $effectiveUnitCost,
            'total_cost_kobo' => $totalCostKobo,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'reason_code' => $reasonCode,
            'user_id' => $userId,
        ]);

        return ['balance' => $balance->fresh(), 'movement' => $movement];
    }

    /**
     * Record outbound stock consumption using FIFO or WAC.
     *
     * @return array{balance: InventoryBalance, movement: StockMovement, unit_cost_kobo: int, total_cost_kobo: int}
     */
    public function recordOutbound(
        mixed $item,
        int $warehouseId,
        float $qty,
        string $movementType,
        string $reasonCode,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?int $binId = null,
        ?int $lotId = null,
        bool $releaseCommitted = false,
        bool $allowNegative = false,
    ): array {
        if (! $item instanceof InventoryItem) {
            throw new \InvalidArgumentException('Expected InventoryItem instance.');
        }
        $qty = round($qty, 2);
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Outbound quantity must be greater than zero.');
        }

        $balance = $this->getOrCreateBalance($item, $warehouseId, $binId);

        $newQty = round((float) $balance->quantity_on_hand - $qty, 2);
        if ($newQty < 0 && ! $allowNegative) {
            throw new \InvalidArgumentException(
                "Insufficient stock on hand for {$item->name} ({$item->sku}) in warehouse #{$warehouseId}."
            );
        }

        $method = $this->effectiveCostingMethod($item);
        $totalCogsKobo = 0;

        if ($method === 'fifo') {
            $remainingToConsume = $qty;
            $layers = InventoryCostLayer::query()
                ->where('inventory_item_id', $item->id)
                ->where('warehouse_id', $warehouseId)
                ->where('quantity_remaining', '>', 0)
                ->orderBy('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($layers as $layer) {
                if ($remainingToConsume <= 0) {
                    break;
                }
                $take = min($remainingToConsume, (float) $layer->quantity_remaining);
                $layerUnitCost = (int) $layer->unit_cost_kobo + (int) $layer->landed_cost_per_unit_kobo;
                $totalCogsKobo += (int) round($take * $layerUnitCost);

                $layer->forceFill([
                    'quantity_remaining' => round((float) $layer->quantity_remaining - $take, 2),
                ])->save();

                $remainingToConsume = round($remainingToConsume - $take, 2);
            }

            if ($remainingToConsume > 0) {
                $fallbackUnit = (int) ($balance->average_cost_kobo ?: $item->unit_cost_kobo);
                $totalCogsKobo += (int) round($remainingToConsume * $fallbackUnit);
            }
        } else {
            $wacUnit = (int) ($balance->average_cost_kobo ?: $item->unit_cost_kobo);
            $totalCogsKobo = (int) round($qty * $wacUnit);
        }

        $unitCostKobo = $qty > 0 ? (int) round($totalCogsKobo / $qty) : (int) $item->unit_cost_kobo;

        $committed = (float) $balance->quantity_committed;
        if ($releaseCommitted) {
            $committed = max(0.0, round($committed - $qty, 2));
        }

        $balance->forceFill([
            'quantity_on_hand' => $newQty,
            'quantity_committed' => $committed,
        ])->save();

        $this->syncItemAggregateOnHand($item);

        $movement = StockMovement::create([
            'inventory_item_id' => $item->id,
            'warehouse_id' => $warehouseId,
            'bin_id' => $binId,
            'lot_id' => $lotId,
            'movement_type' => $movementType,
            'quantity_delta' => -$qty,
            'balance_after' => $newQty,
            'unit_cost_kobo' => $unitCostKobo,
            'total_cost_kobo' => -$totalCogsKobo,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'reason_code' => $reasonCode,
            'user_id' => $userId,
        ]);

        return [
            'balance' => $balance->fresh(),
            'movement' => $movement,
            'unit_cost_kobo' => $unitCostKobo,
            'total_cost_kobo' => $totalCogsKobo,
        ];
    }

    /**
     * Allocate landed cost across received lines by value, quantity, or weight.
     *
     * @param  array<int, array{quantity: float, unit_cost_kobo: int, weight_grams: int}>  $lines
     * @return array<int, int> allocated total kobo per line index
     */
    public function allocateLandedCost(array $lines, int $landedCostKobo, string $method = 'value'): array
    {
        if ($landedCostKobo <= 0 || $lines === []) {
            return array_fill_keys(array_keys($lines), 0);
        }

        $weights = [];
        foreach ($lines as $idx => $line) {
            $qty = max(0.0, (float) $line['quantity']);
            $weights[$idx] = match ($method) {
                'quantity' => $qty,
                'weight' => $qty * max(1, (int) ($line['weight_grams'] ?? 0)),
                default => $qty * max(1, (int) ($line['unit_cost_kobo'] ?? 0)),
            };
        }

        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0) {
            $totalWeight = count($lines);
            foreach ($weights as $idx => $w) {
                $weights[$idx] = 1.0;
            }
        }

        $allocated = [];
        $running = 0;
        $lastKey = array_key_last($lines);

        foreach ($lines as $idx => $_line) {
            if ($idx === $lastKey) {
                $allocated[$idx] = max(0, $landedCostKobo - $running);
            } else {
                $share = (int) floor($landedCostKobo * ($weights[$idx] / $totalWeight));
                $allocated[$idx] = $share;
                $running += $share;
            }
        }

        return $allocated;
    }
}
