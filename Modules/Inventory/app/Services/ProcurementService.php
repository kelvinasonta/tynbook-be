<?php

namespace Modules\Inventory\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProcurementService
{
    public function __construct(
        private readonly InventoryCostingService $costing,
        private readonly AuditLogger $audit,
    ) {}

    public function approvePurchaseOrder(Business $business, User $actor, int $poId, ?string $ip = null): PurchaseOrder
    {
        /** @var PurchaseOrder $po */
        $po = DB::connection('tenant')->transaction(function () use ($poId, $actor): PurchaseOrder {
            $locked = PurchaseOrder::with('items.inventoryItem')->whereKey($poId)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException('Only draft or pending-approval purchase orders can be approved.');
            }

            $locked->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            foreach ($locked->items as $line) {
                if (($line->line_type ?? 'inventory') === 'inventory' && $line->inventoryItem) {
                    $bal = $this->costing->getOrCreateBalance($line->inventoryItem, (int) $locked->warehouse_id);
                    $bal->forceFill([
                        'quantity_incoming' => round((float) $bal->quantity_incoming + (float) $line->quantity_ordered, 2),
                    ])->save();
                }
            }

            return $locked->fresh(['supplier', 'warehouse', 'items.inventoryItem']);
        });

        $this->audit->log($business, $actor, 'inventory.po_approved', $po, ['po_number' => $po->po_number], $ip);

        return $po;
    }

    public function sendPurchaseOrder(Business $business, User $actor, int $poId, ?string $ip = null): PurchaseOrder
    {
        /** @var PurchaseOrder $po */
        $po = DB::connection('tenant')->transaction(function () use ($poId): PurchaseOrder {
            $locked = PurchaseOrder::whereKey($poId)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['draft', 'approved', 'ordered'], true)) {
                throw new InvalidArgumentException('Only draft or approved purchase orders can be marked as sent.');
            }

            $locked->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
            ])->save();

            return $locked->fresh(['supplier', 'warehouse', 'items.inventoryItem']);
        });

        $this->audit->log($business, $actor, 'inventory.po_sent', $po, ['po_number' => $po->po_number], $ip);

        return $po;
    }

    /**
     * Perform 3-way match between PO, Goods Receipts (GRNs), and Vendor Bill lines.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function threeWayMatch(Business $business, User $actor, int $poId, array $data, ?string $ip = null): array
    {
        $po = PurchaseOrder::with(['items', 'goodsReceipts.items'])->findOrFail($poId);
        $billLines = collect($data['bill_lines'] ?? [])->keyBy('purchase_order_item_id');
        $waiveVariance = (bool) ($data['waive_variance'] ?? false);

        $variances = [];
        $hasVariance = false;

        foreach ($po->items as $poItem) {
            $orderedQty = round((float) $poItem->quantity_ordered, 2);
            $receivedQty = round((float) $poItem->quantity_received, 2);
            $billLine = $billLines->get($poItem->id);
            $billedQty = $billLine ? round((float) ($billLine['quantity_billed'] ?? $receivedQty), 2) : $receivedQty;
            $billedUnitCost = $billLine ? (int) ($billLine['unit_cost_kobo'] ?? $poItem->unit_cost_kobo) : (int) $poItem->unit_cost_kobo;

            $qtyVariance = round($billedQty - $receivedQty, 2);
            $priceVarianceKobo = $billedUnitCost - (int) $poItem->unit_cost_kobo;

            if ($qtyVariance != 0.0 || $priceVarianceKobo !== 0) {
                $hasVariance = true;
            }

            $variances[] = [
                'purchase_order_item_id' => $poItem->id,
                'description' => $poItem->description,
                'ordered_qty' => $orderedQty,
                'received_qty' => $receivedQty,
                'billed_qty' => $billedQty,
                'po_unit_cost_kobo' => (int) $poItem->unit_cost_kobo,
                'billed_unit_cost_kobo' => $billedUnitCost,
                'qty_variance' => $qtyVariance,
                'price_variance_kobo' => $priceVarianceKobo,
            ];
        }

        $matchStatus = $hasVariance ? ($waiveVariance ? 'waived' : 'variance') : 'matched';
        $po->forceFill([
            'bill_id' => $data['bill_id'] ?? $po->bill_id,
            'three_way_match_status' => $matchStatus,
            'status' => ($matchStatus === 'matched' || $matchStatus === 'waived') && $po->status === 'received'
                ? 'billed'
                : $po->status,
        ])->save();

        $this->audit->log($business, $actor, 'inventory.po_three_way_match', $po, [
            'po_number' => $po->po_number,
            'three_way_match_status' => $matchStatus,
        ], $ip);

        return [
            'purchase_order' => $po->fresh(['supplier', 'warehouse', 'items.inventoryItem']),
            'three_way_match_status' => $matchStatus,
            'has_variance' => $hasVariance,
            'lines' => $variances,
        ];
    }
}
