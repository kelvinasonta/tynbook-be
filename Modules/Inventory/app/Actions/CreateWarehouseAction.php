<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Inventory\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateWarehouseAction
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Warehouse
    {
        if (! empty($validated['manager_id'])) {
            $this->inventoryService->ensureBusinessMember($business, (int) $validated['manager_id'], 'manager_id');
        }

        $code = isset($validated['code']) && trim($validated['code']) !== ''
            ? strtoupper(trim($validated['code']))
            : $this->inventoryService->generateUniqueWarehouseCode($validated['name']);

        if (Warehouse::where('code', $code)->exists()) {
            throw ValidationException::withMessages([
                'code' => ['A warehouse with this code already exists.'],
            ]);
        }

        /** @var Warehouse $warehouse */
        $warehouse = DB::connection('tenant')->transaction(function () use ($validated, $code): Warehouse {
            $makeDefault = (bool) ($validated['is_default'] ?? false) || Warehouse::count() === 0;

            if ($makeDefault) {
                Warehouse::query()->update(['is_default' => false]);
            }

            return Warehouse::create([
                'name' => trim($validated['name']),
                'code' => $code,
                'location' => $validated['location'] ?? null,
                'manager_id' => $validated['manager_id'] ?? null,
                'is_default' => $makeDefault,
                'is_active' => $validated['is_active'] ?? true,
            ]);
        });

        $this->audit->log($business, $actor, 'inventory.warehouse_created', $warehouse, [
            'name' => $warehouse->name,
            'code' => $warehouse->code,
        ], $ipAddress);

        return $warehouse;
    }
}
