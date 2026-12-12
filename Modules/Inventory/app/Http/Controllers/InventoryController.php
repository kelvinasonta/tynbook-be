<?php

namespace Modules\Inventory\Http\Controllers;

use Modules\Inventory\Actions\AdjustStockAction;
use Modules\Inventory\Actions\CreateInventoryItemAction;
use Modules\Inventory\Actions\CreatePurchaseOrderAction;
use Modules\Inventory\Actions\CreateSupplierAction;
use Modules\Inventory\Actions\CreateWarehouseAction;
use Modules\Inventory\Actions\ReceivePurchaseOrderAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Inventory\Http\Requests\AdjustStockRequest;
use Modules\Inventory\Http\Requests\ReceivePurchaseOrderRequest;
use Modules\Inventory\Http\Requests\StoreInventoryItemRequest;
use Modules\Inventory\Http\Requests\StorePurchaseOrderRequest;
use Modules\Inventory\Http\Requests\StoreSupplierRequest;
use Modules\Inventory\Http\Requests\StoreWarehouseRequest;
use Modules\Shared\Models\Tenant\DeliveryNote;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\InventoryLot;
use Modules\Shared\Models\Tenant\InventorySerial;
use Modules\Shared\Models\Tenant\InventoryUom;
use Modules\Shared\Models\Tenant\InventoryUomConversion;
use Modules\Shared\Models\Tenant\SalesReturn;
use Modules\Shared\Models\Tenant\StockCount;
use Modules\Shared\Models\Tenant\StockMovement;
use Modules\Shared\Models\Tenant\StockTransfer;
use Modules\Shared\Models\Tenant\WarehouseBin;
use Modules\Inventory\Services\EnterpriseWmsService;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Inventory\Services\InventoryService;
use Modules\Inventory\Services\ProcurementService;
use Modules\Inventory\Services\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly InventoryCostingService $costing,
        private readonly StockTransferService $transfers,
        private readonly ProcurementService $procurement,
        private readonly EnterpriseWmsService $wms,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json($this->inventoryService->overview());
    }

    public function listWarehouses(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json(['warehouses' => $this->inventoryService->listWarehouses()]);
    }

    public function storeWarehouse(StoreWarehouseRequest $request, CreateWarehouseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $warehouse = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['warehouse' => $warehouse], 201);
    }

    public function listSuppliers(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'suppliers' => $this->inventoryService->listSuppliers((string) $request->query('search', '')),
        ]);
    }

    public function storeSupplier(StoreSupplierRequest $request, CreateSupplierAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.create');

        $supplier = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['supplier' => $supplier], 201);
    }

    public function listItems(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        $items = $this->inventoryService->listItems([
            'search' => $request->query('search', ''),
            'warehouse_id' => $request->query('warehouse_id'),
            'active_only' => $request->boolean('active_only'),
            'low_stock' => $request->boolean('low_stock'),
        ]);

        return response()->json(['items' => $items]);
    }

    public function storeItem(StoreInventoryItemRequest $request, CreateInventoryItemAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.create');

        $item = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['item' => $item], 201);
    }

    public function adjustStock(AdjustStockRequest $request, int $itemId, AdjustStockAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        $result = $action->execute($business, $request->user(), $itemId, $request->validated(), $request->ip());

        if ($result['error'] !== null) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json([
            'item' => $result['item'],
            'movement' => $result['movement'],
            'low_stock_triggered' => $result['low_stock_triggered'],
        ]);
    }

    public function listPurchaseOrders(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        $purchaseOrders = $this->inventoryService->listPurchaseOrders([
            'status' => $request->query('status'),
            'supplier_id' => $request->query('supplier_id'),
            'warehouse_id' => $request->query('warehouse_id'),
        ]);

        return response()->json(['purchase_orders' => $purchaseOrders]);
    }

    public function storePurchaseOrder(StorePurchaseOrderRequest $request, CreatePurchaseOrderAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.create');

        $response = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json($response, 201);
    }

    public function receivePurchaseOrder(
        ReceivePurchaseOrderRequest $request,
        int $poId,
        ReceivePurchaseOrderAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        $result = $action->execute($business, $request->user(), $poId, $request->validated(), $request->ip());

        if ($result['error'] !== null) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json([
            'purchase_order' => $result['po'],
            'goods_receipt' => $result['grn'],
            'expense' => $result['expense'],
        ]);
    }

    public function getSettings(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json(['settings' => $this->costing->getSettings()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $data = $request->validate([
            'default_costing_method' => ['sometimes', 'in:wac,fifo'],
            'oversell_policy' => ['sometimes', 'in:block,warn'],
            'require_po_approval' => ['sometimes', 'boolean'],
            'auto_reserve_on_order_confirm' => ['sometimes', 'boolean'],
        ]);

        $settings = $this->costing->getSettings();
        $settings->update($data);

        return response()->json(['settings' => $settings->fresh()]);
    }

    public function itemLedger(Request $request, int $itemId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        $item = InventoryItem::with(['balances.warehouse:id,name,code', 'lots', 'serials'])->findOrFail($itemId);
        $movements = StockMovement::where('inventory_item_id', $itemId)
            ->latest('id')
            ->limit(200)
            ->get();

        return response()->json([
            'item' => $item,
            'movements' => $movements,
        ]);
    }

    public function listBins(Request $request, int $warehouseId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'bins' => WarehouseBin::where('warehouse_id', $warehouseId)->orderBy('code')->get(),
        ]);
    }

    public function storeBin(Request $request, int $warehouseId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:80'],
            'aisle' => ['nullable', 'string', 'max:32'],
            'rack' => ['nullable', 'string', 'max:32'],
            'shelf' => ['nullable', 'string', 'max:32'],
        ]);

        return response()->json(['bin' => $this->wms->createBin($warehouseId, $data)], 201);
    }

    public function listTransfers(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        $transfers = StockTransfer::with(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'items.item:id,sku,name,unit'])
            ->latest('id')
            ->limit(200)
            ->get();

        return response()->json(['transfers' => $transfers]);
    }

    public function storeTransfer(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.transfer');

        $data = $request->validate([
            'from_warehouse_id' => ['required', 'integer', 'min:1'],
            'to_warehouse_id' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'dispatch_immediately' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.lot_number' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $transfer = $this->transfers->createTransfer($business, $request->user(), $data, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['transfer' => $transfer], 201);
    }

    public function dispatchTransfer(Request $request, int $transferId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.transfer');

        try {
            $transfer = $this->transfers->dispatchTransfer($business, $request->user(), $transferId, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['transfer' => $transfer]);
    }

    public function receiveTransfer(Request $request, int $transferId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.transfer');

        $data = $request->validate([
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.transfer_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity_received' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $transfer = $this->transfers->receiveTransfer($business, $request->user(), $transferId, $data['items'] ?? null, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['transfer' => $transfer]);
    }

    public function approvePurchaseOrder(Request $request, int $poId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'purchase_orders.approve');

        try {
            $po = $this->procurement->approvePurchaseOrder($business, $request->user(), $poId, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['purchase_order' => $po]);
    }

    public function sendPurchaseOrder(Request $request, int $poId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        try {
            $po = $this->procurement->sendPurchaseOrder($business, $request->user(), $poId, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['purchase_order' => $po]);
    }

    public function threeWayMatchPurchaseOrder(Request $request, int $poId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        $data = $request->validate([
            'bill_id' => ['nullable', 'integer', 'min:1'],
            'waive_variance' => ['sometimes', 'boolean'],
            'bill_lines' => ['nullable', 'array'],
            'bill_lines.*.purchase_order_item_id' => ['required', 'integer', 'min:1'],
            'bill_lines.*.quantity_billed' => ['required', 'numeric', 'min:0'],
            'bill_lines.*.unit_cost_kobo' => ['required', 'integer', 'min:0'],
        ]);

        return response()->json($this->procurement->threeWayMatch($business, $request->user(), $poId, $data, $request->ip()));
    }

    public function listStockCounts(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'stock_counts' => StockCount::with(['warehouse:id,name,code', 'items.item:id,sku,name,unit'])->latest('id')->limit(100)->get(),
        ]);
    }

    public function startStockCount(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.adjust_stock');

        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'scope' => ['nullable', 'in:full,category,abc'],
            'scope_value' => ['nullable', 'string', 'max:80'],
            'blind_mode' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json([
            'stock_count' => $this->wms->startStockCount($business, $request->user(), $data, $request->ip()),
        ], 201);
    }

    public function submitStockCount(Request $request, int $countId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.adjust_stock');

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.stock_count_item_id' => ['required', 'integer', 'min:1'],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.reason_code' => ['nullable', 'in:damaged,shrinkage,expired,found,opening_balance,recount'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $stockCount = $this->wms->submitStockCount($countId, $data['items']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['stock_count' => $stockCount]);
    }

    public function approveStockCount(Request $request, int $countId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.approve_counts');

        try {
            $stockCount = $this->wms->approveStockCount($business, $request->user(), $countId, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['stock_count' => $stockCount]);
    }

    public function listLots(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        $lots = InventoryLot::with(['item:id,sku,name,unit', 'warehouse:id,name,code'])
            ->where('quantity_on_hand', '>', 0)
            ->orderByRaw('expires_at IS NULL, expires_at ASC')
            ->limit(300)
            ->get();

        return response()->json(['lots' => $lots]);
    }

    public function listSerials(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'serials' => InventorySerial::with(['item:id,sku,name,unit', 'warehouse:id,name,code'])->latest('id')->limit(300)->get(),
        ]);
    }

    public function listDeliveryNotes(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'delivery_notes' => DeliveryNote::with(['warehouse:id,name,code', 'items.item:id,sku,name,unit'])->latest('id')->limit(200)->get(),
        ]);
    }

    public function listSalesReturns(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'sales_returns' => SalesReturn::with(['warehouse:id,name,code', 'items.item:id,sku,name,unit'])->latest('id')->limit(200)->get(),
        ]);
    }

    public function storeSalesReturn(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'sales_order_id' => ['nullable', 'integer', 'min:1'],
            'invoice_id' => ['nullable', 'integer', 'min:1'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.disposition' => ['nullable', 'in:restock,damaged'],
            'items.*.unit_cost_kobo' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json([
            'sales_return' => $this->wms->createSalesReturn($business, $request->user(), $data, $request->ip()),
        ], 201);
    }

    public function replenishmentSuggestions(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'suggestions' => $this->wms->getReplenishmentSuggestions(),
        ]);
    }

    public function listUoms(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'uoms' => InventoryUom::orderBy('name')->get(),
            'conversions' => InventoryUomConversion::with(['fromUom:id,code,name', 'toUom:id,code,name'])->get(),
        ]);
    }

    public function storeUom(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $data = $request->validate([
            'code' => ['required', 'string', 'max:16'],
            'name' => ['required', 'string', 'max:64'],
        ]);

        $uom = InventoryUom::firstOrCreate(
            ['code' => strtoupper(trim($data['code']))],
            ['name' => trim($data['name'])]
        );

        return response()->json(['uom' => $uom], 201);
    }

    public function storeUomConversion(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $data = $request->validate([
            'inventory_item_id' => ['nullable', 'integer', 'min:1'],
            'from_uom_id' => ['required', 'integer', 'min:1'],
            'to_uom_id' => ['required', 'integer', 'min:1'],
            'multiplier' => ['required', 'numeric', 'gt:0'],
        ]);

        $conv = InventoryUomConversion::create($data);

        return response()->json(['conversion' => $conv->load(['fromUom:id,code,name', 'toUom:id,code,name'])], 201);
    }

    public function analyticsReport(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json($this->wms->getAnalyticsReport());
    }
}
