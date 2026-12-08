<?php

namespace Modules\Inventory\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\StockTransfer;
use Modules\Shared\Models\Tenant\StockTransferItem;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class StockTransferService
{
    public function __construct(
        private readonly InventoryCostingService $costing,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createTransfer(Business $business, User $actor, array $data, ?string $ip = null): StockTransfer
    {
        $fromId = (int) $data['from_warehouse_id'];
        $toId = (int) $data['to_warehouse_id'];

        if ($fromId === $toId) {
            throw ValidationException::withMessages([
                'to_warehouse_id' => ['Destination warehouse must be different from source warehouse.'],
            ]);
        }

        if (! Warehouse::whereKey($fromId)->exists() || ! Warehouse::whereKey($toId)->exists()) {
            throw ValidationException::withMessages([
                'from_warehouse_id' => ['Selected warehouse does not exist.'],
            ]);
        }

        /** @var StockTransfer $transfer */
        $transfer = DB::connection('tenant')->transaction(function () use ($fromId, $toId, $data, $actor): StockTransfer {
            $seq = StockTransfer::count() + 1;
            $number = sprintf('TRF-%s-%04d', now()->format('Ymd'), $seq);
            while (StockTransfer::where('transfer_number', $number)->exists()) {
                $seq++;
                $number = sprintf('TRF-%s-%04d', now()->format('Ymd'), $seq);
            }

            $created = StockTransfer::create([
                'transfer_number' => $number,
                'from_warehouse_id' => $fromId,
                'to_warehouse_id' => $toId,
                'status' => 'draft',
                'created_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $line) {
                $item = InventoryItem::findOrFail((int) $line['inventory_item_id']);
                StockTransferItem::create([
                    'stock_transfer_id' => $created->id,
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => round((float) $line['quantity'], 2),
                    'unit_cost_kobo' => (int) $item->unit_cost_kobo,
                    'lot_number' => $line['lot_number'] ?? null,
                ]);
            }

            return $created->fresh(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items.item:id,sku,name,unit']);
        });

        $this->audit->log($business, $actor, 'inventory.transfer_created', $transfer, [
            'transfer_number' => $transfer->transfer_number,
        ], $ip);

        if (! empty($data['dispatch_immediately'])) {
            return $this->dispatchTransfer($business, $actor, $transfer->id, $ip);
        }

        return $transfer;
    }

    public function dispatchTransfer(Business $business, User $actor, int $transferId, ?string $ip = null): StockTransfer
    {
        /** @var StockTransfer $transfer */
        $transfer = DB::connection('tenant')->transaction(function () use ($transferId, $actor): StockTransfer {
            $trf = StockTransfer::with('items')->whereKey($transferId)->lockForUpdate()->firstOrFail();
            if ($trf->status !== 'draft') {
                throw new InvalidArgumentException('Only draft stock transfers can be dispatched.');
            }

            foreach ($trf->items as $line) {
                $item = InventoryItem::whereKey($line->inventory_item_id)->lockForUpdate()->firstOrFail();
                $qty = round((float) $line->quantity_requested, 2);

                $out = $this->costing->recordOutbound(
                    item: $item,
                    warehouseId: (int) $trf->from_warehouse_id,
                    qty: $qty,
                    movementType: 'transfer_out',
                    reasonCode: 'transfer_out',
                    reason: "Dispatched transfer {$trf->transfer_number}",
                    referenceType: 'StockTransfer',
                    referenceId: $trf->id,
                    userId: $actor->id,
                );

                $line->forceFill([
                    'quantity_dispatched' => $qty,
                    'unit_cost_kobo' => $out['unit_cost_kobo'],
                ])->save();

                // Track incoming on destination warehouse
                $destBalance = $this->costing->getOrCreateBalance($item, (int) $trf->to_warehouse_id);
                $destBalance->forceFill([
                    'quantity_incoming' => round((float) $destBalance->quantity_incoming + $qty, 2),
                ])->save();
            }

            $trf->forceFill([
                'status' => 'in_transit',
                'dispatched_at' => now(),
            ])->save();

            return $trf->fresh(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items.item:id,sku,name,unit']);
        });

        $this->audit->log($business, $actor, 'inventory.transfer_dispatched', $transfer, [
            'transfer_number' => $transfer->transfer_number,
        ], $ip);

        return $transfer;
    }

    /**
     * @param  array<int, array{transfer_item_id: int, quantity_received: float}>|null  $lineReceipts
     */
    public function receiveTransfer(Business $business, User $actor, int $transferId, ?array $lineReceipts = null, ?string $ip = null): StockTransfer
    {
        /** @var StockTransfer $transfer */
        $transfer = DB::connection('tenant')->transaction(function () use ($transferId, $lineReceipts, $actor): StockTransfer {
            $trf = StockTransfer::with('items')->whereKey($transferId)->lockForUpdate()->firstOrFail();
            if (! in_array($trf->status, ['in_transit', 'partially_received'], true)) {
                throw new InvalidArgumentException('Only in-transit or partially received transfers can be received.');
            }

            $receiptMap = [];
            if ($lineReceipts !== null) {
                foreach ($lineReceipts as $entry) {
                    $receiptMap[(int) $entry['transfer_item_id']] = round((float) $entry['quantity_received'], 2);
                }
            }

            $allReceived = true;

            foreach ($trf->items as $line) {
                $remaining = round((float) $line->quantity_dispatched - (float) $line->quantity_received, 2);
                if ($remaining <= 0) {
                    continue;
                }

                $receiveQty = $lineReceipts !== null
                    ? min($remaining, max(0.0, (float) ($receiptMap[$line->id] ?? 0)))
                    : $remaining;

                if ($receiveQty > 0) {
                    $item = InventoryItem::whereKey($line->inventory_item_id)->lockForUpdate()->firstOrFail();

                    $this->costing->recordInbound(
                        item: $item,
                        warehouseId: (int) $trf->to_warehouse_id,
                        qty: $receiveQty,
                        baseUnitCostKobo: (int) $line->unit_cost_kobo,
                        landedCostPerUnitKobo: 0,
                        movementType: 'transfer_in',
                        reasonCode: 'transfer_in',
                        reason: "Received transfer {$trf->transfer_number}",
                        referenceType: 'StockTransfer',
                        referenceId: $trf->id,
                        userId: $actor->id,
                    );

                    $destBalance = $this->costing->getOrCreateBalance($item, (int) $trf->to_warehouse_id);
                    $destBalance->forceFill([
                        'quantity_incoming' => max(0.0, round((float) $destBalance->quantity_incoming - $receiveQty, 2)),
                    ])->save();

                    $line->forceFill([
                        'quantity_received' => round((float) $line->quantity_received + $receiveQty, 2),
                    ])->save();
                }

                if (round((float) $line->quantity_dispatched - (float) $line->quantity_received, 2) > 0) {
                    $allReceived = false;
                }
            }

            $trf->forceFill([
                'status' => $allReceived ? 'received' : 'partially_received',
                'received_at' => $allReceived ? now() : $trf->received_at,
                'received_by' => $actor->id,
            ])->save();

            return $trf->fresh(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items.item:id,sku,name,unit']);
        });

        $this->audit->log($business, $actor, 'inventory.transfer_received', $transfer, [
            'transfer_number' => $transfer->transfer_number,
            'status' => $transfer->status,
        ], $ip);

        return $transfer;
    }
}
