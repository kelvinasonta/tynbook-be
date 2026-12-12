<?php

namespace Modules\Inventory\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Shared\Models\Tenant\StockMovement;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Shared\Models\Tenant\Warehouse;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $agg = InventoryItem::query()
            ->selectRaw(
                'COUNT(*) as all_skus_count, '
                .'SUM(CASE WHEN is_active THEN 1 ELSE 0 END) as total_skus, '
                .'COALESCE(SUM(CASE WHEN is_active THEN quantity_on_hand ELSE 0 END), 0) as total_stock_units, '
                .'COALESCE(SUM(CASE WHEN is_active THEN ROUND(quantity_on_hand * unit_cost_kobo) ELSE 0 END), 0) as total_cost_valuation_kobo, '
                .'COALESCE(SUM(CASE WHEN is_active THEN ROUND(quantity_on_hand * selling_price_kobo) ELSE 0 END), 0) as total_retail_valuation_kobo, '
                .'SUM(CASE WHEN is_active AND quantity_on_hand <= reorder_level THEN 1 ELSE 0 END) as low_stock_count'
            )
            ->first();

        $lowStockItems = InventoryItem::query()
            ->where('is_active', true)
            ->whereColumn('quantity_on_hand', '<=', 'reorder_level')
            ->with('warehouse:id,name,code')
            ->orderBy('name')
            ->limit(100)
            ->get();

        $recentMovements = StockMovement::query()
            ->with('item:id,sku,name,unit')
            ->latest('id')
            ->limit(20)
            ->get();

        return [
            'summary' => [
                'total_skus' => (int) ($agg->total_skus ?? 0),
                'all_skus_count' => (int) ($agg->all_skus_count ?? 0),
                'total_stock_units' => round((float) ($agg->total_stock_units ?? 0), 2),
                'total_cost_valuation_kobo' => (int) round((float) ($agg->total_cost_valuation_kobo ?? 0)),
                'total_retail_valuation_kobo' => (int) round((float) ($agg->total_retail_valuation_kobo ?? 0)),
                'low_stock_count' => (int) ($agg->low_stock_count ?? 0),
                'warehouses_count' => Warehouse::where('is_active', true)->count(),
                'suppliers_count' => Supplier::count(),
                'open_purchase_orders_count' => PurchaseOrder::whereNotIn('status', ['received', 'cancelled'])->count(),
            ],
            'low_stock_items' => $lowStockItems,
            'recent_movements' => $recentMovements,
        ];
    }

    /**
     * @return Collection<int, Warehouse>
     */
    public function listWarehouses(): Collection
    {
        return Warehouse::query()
            ->withCount('items')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->limit(500)
            ->get();
    }

    /**
     * @return Collection<int, Supplier>
     */
    public function listSuppliers(string $search = ''): Collection
    {
        $search = trim($search);

        return Supplier::query()
            ->when($search !== '', function ($query) use ($search): void {
                $escaped = SecurityHelpers::escapeLike(mb_strtolower($search, 'UTF-8'), '!');
                $pattern = "%{$escaped}%";
                $query->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(contact_name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->orderBy('name')
            ->limit(500)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, InventoryItem>
     */
    public function listItems(array $filters): Collection
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $warehouseId = $filters['warehouse_id'] ?? null;
        $activeOnly = (bool) ($filters['active_only'] ?? false);
        $lowStock = (bool) ($filters['low_stock'] ?? false);

        return InventoryItem::query()
            ->with([
                'warehouse:id,name,code',
                'balances.warehouse:id,name,code',
                'preferredSupplier:id,name',
                'kitComponents.component:id,sku,name,unit',
            ])
            ->when($warehouseId !== null && $warehouseId !== '', fn ($q) => $q->where('warehouse_id', (int) $warehouseId))
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->when($lowStock, fn ($q) => $q->whereColumn('quantity_on_hand', '<=', 'reorder_level'))
            ->when($search !== '', function ($query) use ($search): void {
                $escaped = SecurityHelpers::escapeLike(mb_strtolower($search, 'UTF-8'), '!');
                $pattern = "%{$escaped}%";
                $query->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(sku) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(barcode) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->orderBy('name')
            ->limit(500)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, PurchaseOrder>
     */
    public function listPurchaseOrders(array $filters): Collection
    {
        $status = $filters['status'] ?? null;
        $supplierId = $filters['supplier_id'] ?? null;
        $warehouseId = $filters['warehouse_id'] ?? null;

        return PurchaseOrder::query()
            ->with(['supplier:id,name,contact_name,email,phone', 'warehouse:id,name,code', 'items.inventoryItem:id,sku,name,unit', 'goodsReceipts.items'])
            ->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($supplierId !== null && $supplierId !== '', fn ($q) => $q->where('supplier_id', (int) $supplierId))
            ->when($warehouseId !== null && $warehouseId !== '', fn ($q) => $q->where('warehouse_id', (int) $warehouseId))
            ->latest('id')
            ->limit(500)
            ->get();
    }

    public function ensureBusinessMember(Business $business, int $userId, string $field): void
    {
        $isMember = $business->owner_id === $userId
            || $business->users()->where('users.id', $userId)->exists();

        if (! $isMember) {
            throw ValidationException::withMessages([
                $field => ['Selected user does not belong to this organization.'],
            ]);
        }
    }

    public function generateUniqueWarehouseCode(string $name): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'WH', 0, 4));
        $counter = Warehouse::count() + 1;
        do {
            $candidate = sprintf('%s-%03d', $prefix, $counter);
            $counter++;
        } while (Warehouse::where('code', $candidate)->exists());

        return $candidate;
    }

    public function generateUniqueSku(string $name): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'SKU', 0, 4));
        do {
            $candidate = $prefix.'-'.strtoupper(Str::random(6));
        } while (InventoryItem::where('sku', $candidate)->exists());

        return $candidate;
    }

    public function generateUniquePoNumber(): string
    {
        $date = now()->format('Ymd');
        $seq = PurchaseOrder::count() + 1;
        do {
            $candidate = sprintf('PO-%s-%04d', $date, $seq);
            $seq++;
        } while (PurchaseOrder::where('po_number', $candidate)->exists());

        return $candidate;
    }

    public function generateUniqueExpenseNumber(): string
    {
        $date = now()->format('Ymd');
        $seq = Expense::count() + 1;
        do {
            $candidate = sprintf('EXP-%s-%04d', $date, $seq);
            $seq++;
        } while (Expense::where('expense_number', $candidate)->exists());

        return $candidate;
    }
}
