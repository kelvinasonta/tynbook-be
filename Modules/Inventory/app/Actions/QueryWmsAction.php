<?php

namespace Modules\Inventory\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Inventory\Data\InventoryPayloadData;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Shared\Models\Tenant\DeliveryNote;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\InventoryLot;
use Modules\Shared\Models\Tenant\InventorySerial;
use Modules\Shared\Models\Tenant\InventorySetting;
use Modules\Shared\Models\Tenant\InventoryUom;
use Modules\Shared\Models\Tenant\InventoryUomConversion;
use Modules\Shared\Models\Tenant\SalesReturn;
use Modules\Shared\Models\Tenant\StockCount;
use Modules\Shared\Models\Tenant\StockMovement;
use Modules\Shared\Models\Tenant\StockTransfer;
use Modules\Shared\Models\Tenant\WarehouseBin;

class QueryWmsAction
{
    public function __construct(
        private readonly InventoryCostingService $costing,
    ) {}

    public function updateSettings(InventoryPayloadData $data): InventorySetting
    {
        $settings = $this->costing->getSettings();
        $settings->update($data->attributes);

        return $settings->fresh();
    }

    /**
     * @return array{item: InventoryItem, movements: Collection<int, StockMovement>}
     */
    public function itemLedger(int $itemId): array
    {
        $item = InventoryItem::with(['balances.warehouse:id,name,code', 'lots', 'serials'])->findOrFail($itemId);
        $movements = StockMovement::where('inventory_item_id', $itemId)
            ->latest('id')
            ->limit(200)
            ->get();

        return [
            'item' => $item,
            'movements' => $movements,
        ];
    }

    /**
     * @return Collection<int, WarehouseBin>
     */
    public function listBins(int $warehouseId): Collection
    {
        return WarehouseBin::where('warehouse_id', $warehouseId)->orderBy('code')->get();
    }

    /**
     * @return Collection<int, StockTransfer>
     */
    public function listTransfers(): Collection
    {
        return StockTransfer::with(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items.item:id,sku,name,unit'])
            ->latest('id')
            ->limit(200)
            ->get();
    }

    /**
     * @return Collection<int, StockCount>
     */
    public function listStockCounts(): Collection
    {
        return StockCount::with(['warehouse:id,name,code', 'items.item:id,sku,name,unit'])
            ->latest('id')
            ->limit(100)
            ->get();
    }

    /**
     * @return Collection<int, InventoryLot>
     */
    public function listLots(): Collection
    {
        return InventoryLot::with(['item:id,sku,name,unit', 'warehouse:id,name,code'])
            ->where('quantity_on_hand', '>', 0)
            ->orderByRaw('expires_at IS NULL, expires_at ASC')
            ->limit(300)
            ->get();
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function listSerials(): Collection
    {
        return InventorySerial::with(['item:id,sku,name,unit', 'warehouse:id,name,code'])
            ->latest('id')
            ->limit(300)
            ->get();
    }

    /**
     * @return Collection<int, DeliveryNote>
     */
    public function listDeliveryNotes(): Collection
    {
        return DeliveryNote::with(['warehouse:id,name,code', 'items.item:id,sku,name,unit'])
            ->latest('id')
            ->limit(200)
            ->get();
    }

    /**
     * @return Collection<int, SalesReturn>
     */
    public function listSalesReturns(): Collection
    {
        return SalesReturn::with(['warehouse:id,name,code', 'items.item:id,sku,name,unit'])
            ->latest('id')
            ->limit(200)
            ->get();
    }

    /**
     * @return array{uoms: Collection<int, InventoryUom>, conversions: Collection<int, InventoryUomConversion>}
     */
    public function listUoms(): array
    {
        return [
            'uoms' => InventoryUom::orderBy('name')->get(),
            'conversions' => InventoryUomConversion::with(['fromUom:id,code,name', 'toUom:id,code,name'])->get(),
        ];
    }

    public function storeUom(InventoryPayloadData $data): InventoryUom
    {
        return InventoryUom::firstOrCreate(
            ['code' => strtoupper(trim((string) $data->attributes['code']))],
            ['name' => trim((string) $data->attributes['name'])]
        );
    }

    public function storeUomConversion(InventoryPayloadData $data): InventoryUomConversion
    {
        $conv = InventoryUomConversion::create($data->attributes);

        return $conv->load(['fromUom:id,code,name', 'toUom:id,code,name']);
    }
}
