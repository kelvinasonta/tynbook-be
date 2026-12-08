<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\InventoryKitComponent;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Inventory\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateInventoryItemAction
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly InventoryCostingService $costing,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): InventoryItem
    {
        if (! Warehouse::whereKey((int) $validated['warehouse_id'])->exists()) {
            throw ValidationException::withMessages([
                'warehouse_id' => ['Selected warehouse does not exist.'],
            ]);
        }

        if (! empty($validated['catalog_item_id'])) {
            $catalogExists = CatalogItem::where('business_id', $business->id)
                ->whereKey((int) $validated['catalog_item_id'])
                ->exists();
            if (! $catalogExists) {
                throw ValidationException::withMessages([
                    'catalog_item_id' => ['Selected catalog item does not belong to this organization.'],
                ]);
            }
        }

        if (! empty($validated['responsible_user_id'])) {
            $this->inventoryService->ensureBusinessMember($business, (int) $validated['responsible_user_id'], 'responsible_user_id');
        }

        $sku = isset($validated['sku']) && trim($validated['sku']) !== ''
            ? strtoupper(trim($validated['sku']))
            : $this->inventoryService->generateUniqueSku($validated['name']);

        if (InventoryItem::where('sku', $sku)->exists()) {
            throw ValidationException::withMessages([
                'sku' => ['An inventory item with this SKU already exists.'],
            ]);
        }

        $initialQty = round((float) ($validated['quantity_on_hand'] ?? 0), 2);
        $unitCostKobo = (int) ($validated['unit_cost_kobo'] ?? 0);
        $actorId = $actor->id;

        /** @var InventoryItem $item */
        $item = DB::connection('tenant')->transaction(function () use ($validated, $sku, $initialQty, $unitCostKobo, $actorId): InventoryItem {
            $created = InventoryItem::create([
                'warehouse_id' => (int) $validated['warehouse_id'],
                'catalog_item_id' => $validated['catalog_item_id'] ?? null,
                'sku' => $sku,
                'barcode' => $validated['barcode'] ?? null,
                'name' => trim($validated['name']),
                'category' => $validated['category'] ?? null,
                'unit' => $validated['unit'] ?? 'unit',
                'tracking_mode' => $validated['tracking_mode'] ?? 'none',
                'costing_method' => $validated['costing_method'] ?? null,
                'is_kit' => (bool) ($validated['is_kit'] ?? false),
                'abc_class' => $validated['abc_class'] ?? null,
                'weight_grams' => (int) ($validated['weight_grams'] ?? 0),
                'preferred_supplier_id' => $validated['preferred_supplier_id'] ?? null,
                'quantity_on_hand' => 0,
                'reorder_level' => round((float) ($validated['reorder_level'] ?? 5), 2),
                'safety_stock' => round((float) ($validated['safety_stock'] ?? 0), 2),
                'lead_time_days' => (int) ($validated['lead_time_days'] ?? 0),
                'unit_cost_kobo' => $unitCostKobo,
                'selling_price_kobo' => (int) ($validated['selling_price_kobo'] ?? 0),
                'responsible_user_id' => $validated['responsible_user_id'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            if (! empty($validated['kit_components']) && is_array($validated['kit_components'])) {
                foreach ($validated['kit_components'] as $comp) {
                    InventoryKitComponent::create([
                        'kit_item_id' => $created->id,
                        'component_item_id' => (int) $comp['component_item_id'],
                        'quantity' => round((float) $comp['quantity'], 2),
                    ]);
                }
            }

            if ($initialQty > 0) {
                $this->costing->recordInbound(
                    item: $created,
                    warehouseId: (int) $created->warehouse_id,
                    qty: $initialQty,
                    baseUnitCostKobo: $unitCostKobo,
                    landedCostPerUnitKobo: 0,
                    movementType: 'opening_balance',
                    reasonCode: 'opening_balance',
                    reason: 'Initial stock balance',
                    referenceType: 'InventoryItem',
                    referenceId: $created->id,
                    userId: $actorId,
                );
            } else {
                $this->costing->getOrCreateBalance($created, (int) $created->warehouse_id);
            }

            return $created->fresh();
        });

        $this->audit->log($business, $actor, 'inventory.item_created', $item, [
            'sku' => $item->sku,
            'name' => $item->name,
            'quantity_on_hand' => $item->quantity_on_hand,
        ], $ipAddress);

        return $item->load('warehouse:id,name,code');
    }
}
