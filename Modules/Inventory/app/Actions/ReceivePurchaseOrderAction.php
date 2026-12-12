<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\GoodsReceipt;
use Modules\Shared\Models\Tenant\GoodsReceiptItem;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\InventoryLot;
use Modules\Shared\Models\Tenant\InventorySerial;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Inventory\Services\InventoryService;
use Illuminate\Support\Facades\DB;

class ReceivePurchaseOrderAction
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly InventoryCostingService $costing,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{error: string|null, po: PurchaseOrder, grn: GoodsReceipt|null, expense: Expense|null}
     */
    public function execute(Business $business, User $actor, int $poId, array $validated, ?string $ipAddress = null): array
    {
        $recordExpense = (bool) ($validated['record_expense'] ?? false);
        $landedCostKobo = (int) ($validated['landed_cost_kobo'] ?? 0);
        $landedMethod = (string) ($validated['landed_cost_method'] ?? 'value');
        $partialItems = $validated['items'] ?? null;

        $result = DB::connection('tenant')->transaction(function () use ($poId, $recordExpense, $landedCostKobo, $landedMethod, $partialItems, $validated, $actor): array {
            $po = PurchaseOrder::with(['items', 'supplier'])
                ->whereKey($poId)
                ->lockForUpdate()
                ->first();

            if (! $po) {
                abort(404, 'Purchase order not found.');
            }

            if ($po->status === 'received' || $po->status === 'closed') {
                return [
                    'error' => 'Purchase order has already been received.',
                    'po' => $po,
                    'grn' => null,
                    'expense' => null,
                ];
            }

            if ($po->status === 'cancelled') {
                return [
                    'error' => 'Cancelled purchase orders cannot be received.',
                    'po' => $po,
                    'grn' => null,
                    'expense' => null,
                ];
            }

            $partialMap = [];
            if (is_array($partialItems)) {
                foreach ($partialItems as $entry) {
                    $partialMap[(int) $entry['purchase_order_item_id']] = $entry;
                }
            }

            // Prepare lines to receive in this GRN
            $linesToReceive = [];
            foreach ($po->items as $poItem) {
                $remaining = round((float) $poItem->quantity_ordered - (float) $poItem->quantity_received, 2);
                if ($remaining <= 0) {
                    continue;
                }

                if ($partialItems !== null) {
                    if (! isset($partialMap[$poItem->id])) {
                        continue;
                    }
                    $qty = round((float) $partialMap[$poItem->id]['quantity_received'], 2);
                    if ($qty > $remaining) {
                        return [
                            'error' => "Cannot receive {$qty} for {$poItem->description}; only {$remaining} remaining.",
                            'po' => $po,
                            'grn' => null,
                            'expense' => null,
                        ];
                    }
                    $meta = $partialMap[$poItem->id];
                } else {
                    $qty = $remaining;
                    $meta = [];
                }

                if ($qty > 0) {
                    $linesToReceive[] = [
                        'po_item' => $poItem,
                        'quantity' => $qty,
                        'unit_cost_kobo' => (int) $poItem->unit_cost_kobo,
                        'weight_grams' => (int) ($poItem->weight_grams ?? 0),
                        'lot_number' => $meta['lot_number'] ?? null,
                        'expires_at' => $meta['expires_at'] ?? null,
                        'serial_numbers' => $meta['serial_numbers'] ?? null,
                    ];
                }
            }

            if ($linesToReceive === []) {
                return [
                    'error' => 'No remaining quantities to receive on this purchase order.',
                    'po' => $po,
                    'grn' => null,
                    'expense' => null,
                ];
            }

            $grnSeq = GoodsReceipt::count() + 1;
            $grnNumber = sprintf('GRN-%s-%04d', now()->format('Ymd'), $grnSeq);
            while (GoodsReceipt::where('grn_number', $grnNumber)->exists()) {
                $grnSeq++;
                $grnNumber = sprintf('GRN-%s-%04d', now()->format('Ymd'), $grnSeq);
            }

            $grn = GoodsReceipt::create([
                'grn_number' => $grnNumber,
                'purchase_order_id' => $po->id,
                'warehouse_id' => $po->warehouse_id,
                'received_by' => $actor->id,
                'received_at' => now(),
                'landed_cost_kobo' => $landedCostKobo,
                'landed_cost_method' => $landedMethod,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Allocate landed costs only across inventory lines
            $inventoryLineInputs = [];
            foreach ($linesToReceive as $idx => $entry) {
                if (($entry['po_item']->line_type ?? 'inventory') === 'inventory' && $entry['po_item']->inventory_item_id) {
                    $inventoryLineInputs[$idx] = [
                        'quantity' => $entry['quantity'],
                        'unit_cost_kobo' => $entry['unit_cost_kobo'],
                        'weight_grams' => $entry['weight_grams'],
                    ];
                }
            }
            $landedAllocations = $this->costing->allocateLandedCost($inventoryLineInputs, $landedCostKobo, $landedMethod);

            foreach ($linesToReceive as $idx => $entry) {
                $poItem = $entry['po_item'];
                $qty = $entry['quantity'];
                $allocatedLanded = (int) ($landedAllocations[$idx] ?? 0);
                $landedPerUnit = $qty > 0 ? (int) round($allocatedLanded / $qty) : 0;

                if (($poItem->line_type ?? 'inventory') === 'inventory' && $poItem->inventory_item_id) {
                    $invItem = InventoryItem::whereKey($poItem->inventory_item_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $lotId = null;
                    if (! empty($entry['lot_number'])) {
                        $lot = InventoryLot::firstOrCreate(
                            [
                                'inventory_item_id' => $invItem->id,
                                'warehouse_id' => $po->warehouse_id,
                                'lot_number' => trim((string) $entry['lot_number']),
                            ],
                            [
                                'quantity_on_hand' => 0,
                                'quantity_committed' => 0,
                                'expires_at' => $entry['expires_at'] ?? null,
                                'unit_cost_kobo' => $poItem->unit_cost_kobo + $landedPerUnit,
                            ]
                        );
                        $lot->forceFill([
                            'quantity_on_hand' => round((float) $lot->quantity_on_hand + $qty, 2),
                        ])->save();
                        $lotId = $lot->id;
                    }

                    if (! empty($entry['serial_numbers']) && is_array($entry['serial_numbers'])) {
                        foreach ($entry['serial_numbers'] as $sn) {
                            InventorySerial::create([
                                'inventory_item_id' => $invItem->id,
                                'warehouse_id' => $po->warehouse_id,
                                'lot_id' => $lotId,
                                'serial_number' => trim((string) $sn),
                                'status' => 'in_stock',
                                'unit_cost_kobo' => $poItem->unit_cost_kobo + $landedPerUnit,
                                'reference_type' => 'GoodsReceipt',
                                'reference_id' => $grn->id,
                            ]);
                        }
                    }

                    $this->costing->recordInbound(
                        item: $invItem,
                        warehouseId: (int) $po->warehouse_id,
                        qty: $qty,
                        baseUnitCostKobo: (int) $poItem->unit_cost_kobo,
                        landedCostPerUnitKobo: $landedPerUnit,
                        movementType: 'purchase_receipt',
                        reasonCode: 'purchase_receipt',
                        reason: "Received {$grnNumber} against PO {$po->po_number}",
                        referenceType: 'PurchaseOrder',
                        referenceId: $po->id,
                        userId: $actor->id,
                        lotId: $lotId,
                    );

                    // Decrement incoming quantity on balance
                    $bal = $this->costing->getOrCreateBalance($invItem, (int) $po->warehouse_id);
                    $bal->forceFill([
                        'quantity_incoming' => max(0.0, round((float) $bal->quantity_incoming - $qty, 2)),
                    ])->save();
                }

                $poItem->forceFill([
                    'quantity_received' => round((float) $poItem->quantity_received + $qty, 2),
                ])->save();

                GoodsReceiptItem::create([
                    'goods_receipt_id' => $grn->id,
                    'purchase_order_item_id' => $poItem->id,
                    'inventory_item_id' => $poItem->inventory_item_id,
                    'quantity_received' => $qty,
                    'unit_cost_kobo' => (int) $poItem->unit_cost_kobo,
                    'landed_cost_allocated_kobo' => $allocatedLanded,
                    'lot_number' => $entry['lot_number'],
                    'expires_at' => $entry['expires_at'],
                    'serial_numbers' => $entry['serial_numbers'],
                ]);
            }

            $po->refresh();
            $allReceived = $po->items->every(
                fn ($item): bool => round((float) $item->quantity_ordered - (float) $item->quantity_received, 2) <= 0
            );

            $expense = null;
            if ($recordExpense && ! $po->expense_id) {
                $expense = Expense::create([
                    'expense_number' => $this->inventoryService->generateUniqueExpenseNumber(),
                    'title' => "Inventory Purchase ({$po->po_number})",
                    'category' => $validated['expense_category'] ?? 'inventory_procurement',
                    'vendor_name' => $po->supplier?->name,
                    'supplier_id' => $po->supplier_id,
                    'amount_kobo' => $po->total_kobo + $landedCostKobo,
                    'tax_kobo' => 0,
                    'expense_date' => now()->toDateString(),
                    'payment_method' => $validated['payment_method'] ?? 'bank_transfer',
                    'reference' => $po->po_number,
                    'status' => Expense::STATUS_APPROVED,
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                    'created_by' => $actor->id,
                    'notes' => $validated['notes'] ?? "Auto-recorded upon receiving purchase order {$po->po_number}",
                ]);

                $po->expense_id = $expense->id;
            }

            $po->landed_cost_total_kobo = (int) $po->landed_cost_total_kobo + $landedCostKobo;
            $po->status = $allReceived ? 'received' : 'partially_received';
            if ($allReceived) {
                $po->received_at = now();
            }
            $po->save();

            return [
                'error' => null,
                'po' => $po->fresh(['supplier', 'warehouse', 'items.inventoryItem', 'goodsReceipts.items']),
                'grn' => $grn->fresh('items'),
                'expense' => $expense,
            ];
        });

        if ($result['error'] !== null) {
            return $result;
        }

        /** @var PurchaseOrder $po */
        $po = $result['po'];
        /** @var Expense|null $expense */
        $expense = $result['expense'];

        $this->audit->log($business, $actor, 'inventory.po_received', $po, [
            'po_number' => $po->po_number,
            'grn_number' => $result['grn']?->grn_number,
            'total_kobo' => $po->total_kobo,
            'landed_cost_kobo' => $landedCostKobo,
            'expense_id' => $expense?->id,
        ], $ipAddress);

        $this->notifications->pulse($business, 'inventory.po_received', [
            'purchase_order_id' => $po->id,
            'po_number' => $po->po_number,
            'total_kobo' => $po->total_kobo,
            'expense_id' => $expense?->id,
        ]);

        return $result;
    }
}
