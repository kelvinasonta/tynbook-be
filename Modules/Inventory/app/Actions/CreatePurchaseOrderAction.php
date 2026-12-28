<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Shared\Models\Tenant\PurchaseOrderItem;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Inventory\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreatePurchaseOrderAction
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly InventoryCostingService $costing,
        private readonly ApprovalWorkflowService $approvalWorkflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): array
    {
        if (! Supplier::whereKey((int) $validated['supplier_id'])->exists()) {
            throw ValidationException::withMessages([
                'supplier_id' => ['Selected supplier does not exist.'],
            ]);
        }

        if (! Warehouse::whereKey((int) $validated['warehouse_id'])->exists()) {
            throw ValidationException::withMessages([
                'warehouse_id' => ['Selected warehouse does not exist.'],
            ]);
        }

        $requestedItemIds = collect($validated['items'])
            ->filter(fn (array $line): bool => ($line['line_type'] ?? 'inventory') === 'inventory' && ! empty($line['inventory_item_id']))
            ->pluck('inventory_item_id')
            ->map('intval')
            ->unique()
            ->values();
        $inventoryItems = InventoryItem::whereIn('id', $requestedItemIds)->get()->keyBy('id');
        if ($inventoryItems->count() !== $requestedItemIds->count()) {
            throw ValidationException::withMessages([
                'items' => ['One or more inventory items do not exist.'],
            ]);
        }

        $poNumber = isset($validated['po_number']) && trim($validated['po_number']) !== ''
            ? strtoupper(trim($validated['po_number']))
            : $this->inventoryService->generateUniquePoNumber();

        if (PurchaseOrder::where('po_number', $poNumber)->exists()) {
            throw ValidationException::withMessages([
                'po_number' => ['A purchase order with this PO number already exists.'],
            ]);
        }

        $actorId = $actor->id;
        $requestedStatus = $validated['status'] ?? 'ordered';

        /** @var PurchaseOrder $purchaseOrder */
        $purchaseOrder = DB::connection('tenant')->transaction(function () use ($validated, $inventoryItems, $poNumber, $actorId): PurchaseOrder {
            $totalKobo = 0;
            $preparedLines = [];

            foreach ($validated['items'] as $line) {
                $lineType = $line['line_type'] ?? 'inventory';
                $invItem = $lineType === 'inventory' && ! empty($line['inventory_item_id'])
                    ? $inventoryItems->get((int) $line['inventory_item_id'])
                    : null;

                if ($lineType === 'inventory' && ! $invItem) {
                    throw ValidationException::withMessages([
                        'items' => ['Inventory line items require a valid inventory_item_id.'],
                    ]);
                }

                $qty = round((float) $line['quantity_ordered'], 2);
                $unitCost = (int) $line['unit_cost_kobo'];
                $lineTotal = (int) round($qty * $unitCost);
                $totalKobo += $lineTotal;

                $preparedLines[] = [
                    'line_type' => $lineType,
                    'inventory_item_id' => $invItem?->id,
                    'description' => $line['description'] ?? ($invItem?->name ?? 'Service item'),
                    'quantity_ordered' => $qty,
                    'quantity_received' => 0,
                    'unit_cost_kobo' => $unitCost,
                    'line_total_kobo' => $lineTotal,
                    'weight_grams' => (int) ($line['weight_grams'] ?? $invItem?->weight_grams ?? 0),
                ];
            }

            $status = $validated['status'] ?? 'ordered';

            $po = PurchaseOrder::create([
                'po_number' => $poNumber,
                'supplier_id' => (int) $validated['supplier_id'],
                'warehouse_id' => (int) $validated['warehouse_id'],
                'order_date' => $validated['order_date'] ?? now()->toDateString(),
                'expected_date' => $validated['expected_date'] ?? null,
                'status' => $status,
                'total_kobo' => $totalKobo,
                'created_by' => $actorId,
                'sent_at' => in_array($status, ['ordered', 'sent'], true) ? now() : null,
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($preparedLines as $line) {
                PurchaseOrderItem::create($line + ['purchase_order_id' => $po->id]);
            }

            return $po;
        });

        $poApprovalGate = null;
        $effectiveStatus = $purchaseOrder->status;
        if (in_array($requestedStatus, ['ordered', 'sent', 'approved'], true)) {
            $gate = $this->approvalWorkflows->evaluateGate(
                $business,
                $actor,
                'purchase_order.issue',
                'purchase_order',
                $purchaseOrder->id,
                "Issue Purchase Order {$purchaseOrder->po_number}",
                (int) $purchaseOrder->total_kobo,
                $purchaseOrder->notes,
                ['po_number' => $purchaseOrder->po_number],
                $ipAddress
            );
            if ($gate['blocked']) {
                $purchaseOrder->update(['status' => 'draft']);
                $effectiveStatus = 'draft';
                $poApprovalGate = $gate;
            }
        }

        if (in_array($effectiveStatus, ['ordered', 'sent', 'approved'], true)) {
            foreach ($preparedLines as $line) {
                if ($line['line_type'] === 'inventory' && $line['inventory_item_id']) {
                    $invItem = $inventoryItems->get((int) $line['inventory_item_id']);
                    if ($invItem) {
                        $bal = $this->costing->getOrCreateBalance($invItem, (int) $purchaseOrder->warehouse_id);
                        $bal->forceFill([
                            'quantity_incoming' => round((float) $bal->quantity_incoming + (float) $line['quantity_ordered'], 2),
                        ])->save();
                    }
                }
            }
        }

        $this->audit->log($business, $actor, 'inventory.po_created', $purchaseOrder, [
            'po_number' => $purchaseOrder->po_number,
            'total_kobo' => $purchaseOrder->total_kobo,
        ], $ipAddress);

        $response = [
            'purchase_order' => $purchaseOrder->fresh(['supplier', 'warehouse', 'items.inventoryItem']),
        ];
        if ($poApprovalGate) {
            $response['approval_required'] = true;
            $response['message'] = $poApprovalGate['message'];
            $response['approval_request'] = $this->approvalWorkflows
                ->enrichRequests($business, $actor, collect([$poApprovalGate['approval_request']]))
                ->first();
        }

        return $response;
    }
}
