<?php

namespace Modules\Inventory\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\DeliveryNote;
use Modules\Shared\Models\Tenant\InventoryBalance;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\InventoryKitComponent;
use Modules\Shared\Models\Tenant\InventoryLot;
use Modules\Shared\Models\Tenant\InventorySerial;
use Modules\Shared\Models\Tenant\InventoryUom;
use Modules\Shared\Models\Tenant\InventoryUomConversion;
use Modules\Shared\Models\Tenant\SalesReturn;
use Modules\Shared\Models\Tenant\SalesReturnItem;
use Modules\Shared\Models\Tenant\StockCount;
use Modules\Shared\Models\Tenant\StockCountItem;
use Modules\Shared\Models\Tenant\StockMovement;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Shared\Models\Tenant\WarehouseBin;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EnterpriseWmsService
{
    public function __construct(
        private readonly InventoryCostingService $costing,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createBin(int $warehouseId, array $data): WarehouseBin
    {
        Warehouse::findOrFail($warehouseId);

        return WarehouseBin::create([
            'warehouse_id' => $warehouseId,
            'code' => strtoupper(trim((string) $data['code'])),
            'name' => trim((string) $data['name']),
            'aisle' => $data['aisle'] ?? null,
            'rack' => $data['rack'] ?? null,
            'shelf' => $data['shelf'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createSalesReturn(Business $business, User $actor, array $data, ?string $ip = null): SalesReturn
    {
        /** @var SalesReturn $rma */
        $rma = DB::connection('tenant')->transaction(function () use ($data, $actor): SalesReturn {
            $seq = SalesReturn::count() + 1;
            $rmaNumber = sprintf('RMA-%s-%04d', now()->format('Ymd'), $seq);
            while (SalesReturn::where('rma_number', $rmaNumber)->exists()) {
                $seq++;
                $rmaNumber = sprintf('RMA-%s-%04d', now()->format('Ymd'), $seq);
            }

            $warehouseId = (int) $data['warehouse_id'];

            $created = SalesReturn::create([
                'rma_number' => $rmaNumber,
                'sales_order_id' => $data['sales_order_id'] ?? null,
                'invoice_id' => $data['invoice_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'warehouse_id' => $warehouseId,
                'status' => 'received',
                'reason' => $data['reason'] ?? 'Customer return',
                'received_at' => now(),
                'created_by' => $actor->id,
            ]);

            foreach ($data['items'] as $line) {
                $item = InventoryItem::whereKey((int) $line['inventory_item_id'])->lockForUpdate()->firstOrFail();
                $qty = round((float) $line['quantity'], 2);
                $disposition = $line['disposition'] ?? 'restock';
                $unitCost = (int) ($line['unit_cost_kobo'] ?? $item->unit_cost_kobo);

                SalesReturnItem::create([
                    'sales_return_id' => $created->id,
                    'inventory_item_id' => $item->id,
                    'quantity' => $qty,
                    'disposition' => $disposition,
                    'unit_cost_kobo' => $unitCost,
                ]);

                if ($disposition === 'restock') {
                    $this->costing->recordInbound(
                        item: $item,
                        warehouseId: $warehouseId,
                        qty: $qty,
                        baseUnitCostKobo: $unitCost,
                        landedCostPerUnitKobo: 0,
                        movementType: 'sales_return',
                        reasonCode: 'sales_return',
                        reason: "Restocked via {$rmaNumber}",
                        referenceType: 'SalesReturn',
                        referenceId: $created->id,
                        userId: $actor->id,
                    );
                } else {
                    $bal = $this->costing->getOrCreateBalance($item, $warehouseId);
                    StockMovement::create([
                        'inventory_item_id' => $item->id,
                        'warehouse_id' => $warehouseId,
                        'movement_type' => 'sales_return_damaged',
                        'quantity_delta' => 0,
                        'balance_after' => (float) $bal->quantity_on_hand,
                        'unit_cost_kobo' => $unitCost,
                        'total_cost_kobo' => 0,
                        'reference_type' => 'SalesReturn',
                        'reference_id' => $created->id,
                        'reason' => "Damaged return via {$rmaNumber}",
                        'reason_code' => 'damaged',
                        'user_id' => $actor->id,
                    ]);
                }
            }

            return $created->fresh(['warehouse:id,name,code', 'items.item:id,sku,name,unit']);
        });

        $this->audit->log($business, $actor, 'inventory.rma_created', $rma, [
            'rma_number' => $rma->rma_number,
        ], $ip);

        return $rma;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function startStockCount(Business $business, User $actor, array $data, ?string $ip = null): StockCount
    {
        $warehouseId = (int) $data['warehouse_id'];
        Warehouse::findOrFail($warehouseId);

        /** @var StockCount $count */
        $count = DB::connection('tenant')->transaction(function () use ($warehouseId, $data, $actor): StockCount {
            $seq = StockCount::count() + 1;
            $number = sprintf('CNT-%s-%04d', now()->format('Ymd'), $seq);
            while (StockCount::where('count_number', $number)->exists()) {
                $seq++;
                $number = sprintf('CNT-%s-%04d', now()->format('Ymd'), $seq);
            }

            $scope = $data['scope'] ?? 'full';
            $scopeValue = $data['scope_value'] ?? null;

            $created = StockCount::create([
                'count_number' => $number,
                'warehouse_id' => $warehouseId,
                'scope' => $scope,
                'scope_value' => $scopeValue,
                'blind_mode' => (bool) ($data['blind_mode'] ?? true),
                'status' => 'in_progress',
                'started_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            $itemsQuery = InventoryItem::where('is_active', true)->where('is_kit', false);
            if ($scope === 'category' && $scopeValue) {
                $itemsQuery->where('category', $scopeValue);
            } elseif ($scope === 'abc' && $scopeValue) {
                $itemsQuery->where('abc_class', strtoupper($scopeValue));
            }

            $items = $itemsQuery->orderBy('name')->get();
            foreach ($items as $item) {
                $bal = $this->costing->getOrCreateBalance($item, $warehouseId);
                StockCountItem::create([
                    'stock_count_id' => $created->id,
                    'inventory_item_id' => $item->id,
                    'system_quantity' => (float) $bal->quantity_on_hand,
                    'unit_cost_kobo' => (int) ($bal->average_cost_kobo ?: $item->unit_cost_kobo),
                ]);
            }

            return $created->fresh(['warehouse:id,name,code', 'items.item:id,sku,name,unit,category,abc_class']);
        });

        $this->audit->log($business, $actor, 'inventory.stock_count_started', $count, [
            'count_number' => $count->count_number,
        ], $ip);

        return $count;
    }

    /**
     * @param  array<int, array{stock_count_item_id: int, counted_quantity: float, reason_code?: string, notes?: string}>  $lines
     */
    public function submitStockCount(int $countId, array $lines): StockCount
    {
        return DB::connection('tenant')->transaction(function () use ($countId, $lines): StockCount {
            $count = StockCount::with('items')->whereKey($countId)->lockForUpdate()->firstOrFail();
            if (! in_array($count->status, ['in_progress', 'pending_approval'], true)) {
                throw new InvalidArgumentException('Stock count cannot be edited in its current status.');
            }

            $lineMap = collect($lines)->keyBy('stock_count_item_id');

            foreach ($count->items as $item) {
                if (! $lineMap->has($item->id)) {
                    continue;
                }
                $entry = $lineMap->get($item->id);
                $counted = round((float) $entry['counted_quantity'], 2);
                $variance = round($counted - (float) $item->system_quantity, 2);

                $item->forceFill([
                    'counted_quantity' => $counted,
                    'variance' => $variance,
                    'reason_code' => $entry['reason_code'] ?? 'recount',
                    'notes' => $entry['notes'] ?? null,
                ])->save();
            }

            $count->forceFill(['status' => 'pending_approval'])->save();

            return $count->fresh(['warehouse:id,name,code', 'items.item:id,sku,name,unit']);
        });
    }

    public function approveStockCount(Business $business, User $actor, int $countId, ?string $ip = null): StockCount
    {
        /** @var StockCount $count */
        $count = DB::connection('tenant')->transaction(function () use ($countId, $actor): StockCount {
            $locked = StockCount::with('items')->whereKey($countId)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending_approval') {
                throw new InvalidArgumentException('Only pending-approval stock counts can be approved.');
            }

            foreach ($locked->items as $line) {
                if ($line->counted_quantity === null) {
                    continue;
                }
                $variance = round((float) $line->variance, 2);
                if ($variance == 0.0) {
                    continue;
                }

                $invItem = InventoryItem::whereKey($line->inventory_item_id)->lockForUpdate()->firstOrFail();
                $reasonCode = $line->reason_code ?: 'recount';
                $reason = "Cycle count {$locked->count_number} variance ({$variance})";

                if ($variance > 0) {
                    $this->costing->recordInbound(
                        item: $invItem,
                        warehouseId: (int) $locked->warehouse_id,
                        qty: $variance,
                        baseUnitCostKobo: (int) ($line->unit_cost_kobo ?: $invItem->unit_cost_kobo),
                        landedCostPerUnitKobo: 0,
                        movementType: 'cycle_count',
                        reasonCode: $reasonCode,
                        reason: $reason,
                        referenceType: 'StockCount',
                        referenceId: $locked->id,
                        userId: $actor->id,
                    );
                } else {
                    $this->costing->recordOutbound(
                        item: $invItem,
                        warehouseId: (int) $locked->warehouse_id,
                        qty: abs($variance),
                        movementType: 'cycle_count',
                        reasonCode: $reasonCode,
                        reason: $reason,
                        referenceType: 'StockCount',
                        referenceId: $locked->id,
                        userId: $actor->id,
                        allowNegative: true,
                    );
                }
            }

            $locked->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            return $locked->fresh(['warehouse:id,name,code', 'items.item:id,sku,name,unit']);
        });

        $this->audit->log($business, $actor, 'inventory.stock_count_approved', $count, [
            'count_number' => $count->count_number,
        ], $ip);

        return $count;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getReplenishmentSuggestions(): array
    {
        $items = InventoryItem::with(['warehouse:id,name,code', 'preferredSupplier:id,name', 'balances.warehouse:id,name,code'])
            ->where('is_active', true)
            ->where('is_kit', false)
            ->get();

        $suggestions = [];
        foreach ($items as $item) {
            $balances = $item->balances;
            if ($balances->isEmpty()) {
                $available = (float) $item->quantity_on_hand;
                $incoming = 0.0;
                $reorderPoint = (float) $item->reorder_level;
                $safety = (float) ($item->safety_stock ?? 0);
                if (($available + $incoming) <= ($reorderPoint + $safety)) {
                    $suggestedQty = max(1.0, round(($reorderPoint + $safety) * 2 - ($available + $incoming), 2));
                    $suggestions[] = [
                        'inventory_item_id' => $item->id,
                        'sku' => $item->sku,
                        'name' => $item->name,
                        'warehouse_id' => $item->warehouse_id,
                        'warehouse_name' => $item->warehouse?->name,
                        'preferred_supplier_id' => $item->preferred_supplier_id,
                        'preferred_supplier_name' => $item->preferredSupplier?->name,
                        'quantity_available' => $available,
                        'quantity_incoming' => $incoming,
                        'reorder_point' => $reorderPoint,
                        'safety_stock' => $safety,
                        'lead_time_days' => (int) ($item->lead_time_days ?? 0),
                        'suggested_order_qty' => $suggestedQty,
                        'unit_cost_kobo' => (int) $item->unit_cost_kobo,
                    ];
                }
                continue;
            }

            foreach ($balances as $bal) {
                $available = $bal->quantity_available;
                $incoming = (float) $bal->quantity_incoming;
                $reorderPoint = (float) ($bal->reorder_point ?? $item->reorder_level);
                $safety = (float) ($bal->safety_stock ?? $item->safety_stock ?? 0);

                if (($available + $incoming) <= ($reorderPoint + $safety)) {
                    $suggestedQty = max(1.0, round(($reorderPoint + $safety) * 2 - ($available + $incoming), 2));
                    $suggestions[] = [
                        'inventory_item_id' => $item->id,
                        'sku' => $item->sku,
                        'name' => $item->name,
                        'warehouse_id' => $bal->warehouse_id,
                        'warehouse_name' => $bal->warehouse?->name,
                        'preferred_supplier_id' => $item->preferred_supplier_id,
                        'preferred_supplier_name' => $item->preferredSupplier?->name,
                        'quantity_available' => $available,
                        'quantity_incoming' => $incoming,
                        'reorder_point' => $reorderPoint,
                        'safety_stock' => $safety,
                        'lead_time_days' => (int) ($item->lead_time_days ?? 0),
                        'suggested_order_qty' => $suggestedQty,
                        'unit_cost_kobo' => (int) ($bal->average_cost_kobo ?: $item->unit_cost_kobo),
                    ];
                }
            }
        }

        return $suggestions;
    }

    public function computeKitAvailableQuantity(InventoryItem $kit, ?int $warehouseId = null): float
    {
        $components = InventoryKitComponent::where('kit_item_id', $kit->id)->get();
        if ($components->isEmpty()) {
            return 0.0;
        }

        $minKits = null;
        foreach ($components as $comp) {
            if ((float) $comp->quantity <= 0) {
                continue;
            }
            $query = InventoryBalance::where('inventory_item_id', $comp->component_item_id);
            if ($warehouseId !== null) {
                $query->where('warehouse_id', $warehouseId);
            }
            $available = (float) $query->get()->sum(fn (InventoryBalance $b) => $b->quantity_available);
            $possible = floor($available / (float) $comp->quantity);
            $minKits = $minKits === null ? $possible : min($minKits, $possible);
        }

        return (float) ($minKits ?? 0.0);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAnalyticsReport(): array
    {
        $warehouses = Warehouse::where('is_active', true)->get();
        $balances = InventoryBalance::with(['item:id,sku,name,unit,unit_cost_kobo,selling_price_kobo,reorder_level', 'warehouse:id,name,code'])->get();

        $valuationByWarehouse = [];
        foreach ($warehouses as $wh) {
            $whBalances = $balances->where('warehouse_id', $wh->id);
            $costValue = (int) $whBalances->sum(fn (InventoryBalance $b) => (int) round((float) $b->quantity_on_hand * (int) ($b->average_cost_kobo ?: $b->item?->unit_cost_kobo ?? 0)));
            $retailValue = (int) $whBalances->sum(fn (InventoryBalance $b) => (int) round((float) $b->quantity_on_hand * (int) ($b->item?->selling_price_kobo ?? 0)));
            $units = round((float) $whBalances->sum('quantity_on_hand'), 2);

            $valuationByWarehouse[] = [
                'warehouse_id' => $wh->id,
                'warehouse_name' => $wh->name,
                'warehouse_code' => $wh->code,
                'total_units' => $units,
                'cost_valuation_kobo' => $costValue,
                'retail_valuation_kobo' => $retailValue,
            ];
        }

        $now = now();
        $aging = ['0_30' => 0, '31_60' => 0, '61_90' => 0, '91_180' => 0, '180_plus' => 0];
        $items = InventoryItem::where('is_active', true)->where('quantity_on_hand', '>', 0)->get();
        $deadStock = [];

        $lastOutboundByItem = StockMovement::query()
            ->where('quantity_delta', '<', 0)
            ->selectRaw('inventory_item_id, MAX(created_at) as last_out_at, SUM(ABS(total_cost_kobo)) as cogs_kobo, SUM(ABS(quantity_delta)) as units_sold')
            ->groupBy('inventory_item_id')
            ->get()
            ->keyBy('inventory_item_id');

        foreach ($items as $item) {
            $lastOut = $lastOutboundByItem->get($item->id);
            $refDate = $lastOut?->last_out_at ? \Illuminate\Support\Carbon::parse($lastOut->last_out_at) : $item->created_at;
            $days = $refDate ? (int) $refDate->diffInDays($now) : 0;
            $val = (int) round((float) $item->quantity_on_hand * (int) $item->unit_cost_kobo);

            if ($days <= 30) {
                $aging['0_30'] += $val;
            } elseif ($days <= 60) {
                $aging['31_60'] += $val;
            } elseif ($days <= 90) {
                $aging['61_90'] += $val;
            } elseif ($days <= 180) {
                $aging['91_180'] += $val;
            } else {
                $aging['180_plus'] += $val;
                $deadStock[] = [
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'quantity_on_hand' => (float) $item->quantity_on_hand,
                    'valuation_kobo' => $val,
                    'days_since_last_movement' => $days,
                ];
            }
        }

        $totalInventoryValue = max(1, (int) $items->sum(fn (InventoryItem $i) => (int) round((float) $i->quantity_on_hand * (int) $i->unit_cost_kobo)));
        $totalCogsKobo = (int) $lastOutboundByItem->sum('cogs_kobo');
        $turnoverRatio = round($totalCogsKobo / $totalInventoryValue, 2);

        $expiringLots = InventoryLot::with(['item:id,sku,name,unit', 'warehouse:id,name,code'])
            ->where('quantity_on_hand', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays(45)->toDateString())
            ->orderBy('expires_at')
            ->limit(50)
            ->get();

        $marginBySku = $items->take(50)->map(function (InventoryItem $item) use ($lastOutboundByItem): array {
            $out = $lastOutboundByItem->get($item->id);
            $unitsSold = round((float) ($out->units_sold ?? 0), 2);
            $cogs = (int) ($out->cogs_kobo ?? 0);
            $revenueEst = (int) round($unitsSold * (int) $item->selling_price_kobo);
            $grossMargin = $revenueEst - $cogs;

            return [
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'units_sold' => $unitsSold,
                'cogs_kobo' => $cogs,
                'estimated_revenue_kobo' => $revenueEst,
                'gross_margin_kobo' => $grossMargin,
            ];
        })->values();

        return [
            'valuation_by_warehouse' => $valuationByWarehouse,
            'aging_kobo' => $aging,
            'dead_stock' => $deadStock,
            'total_cogs_kobo' => $totalCogsKobo,
            'stock_turnover_ratio' => $turnoverRatio,
            'expiring_lots' => $expiringLots,
            'margin_by_sku' => $marginBySku,
        ];
    }
}
