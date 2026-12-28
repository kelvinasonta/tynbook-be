<?php

namespace Modules\Inventory\Http\Controllers;

use Modules\Inventory\Actions\AdjustStockAction;
use Modules\Inventory\Actions\CreateInventoryItemAction;
use Modules\Inventory\Actions\CreatePurchaseOrderAction;
use Modules\Inventory\Actions\CreateSupplierAction;
use Modules\Inventory\Actions\CreateWarehouseAction;
use Modules\Inventory\Actions\QueryWmsAction;
use Modules\Inventory\Actions\ReceivePurchaseOrderAction;
use Modules\Inventory\Data\InventoryPayloadData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Inventory\Http\Requests\AdjustStockRequest;
use Modules\Inventory\Http\Requests\ReceivePurchaseOrderRequest;
use Modules\Inventory\Http\Requests\ReceiveStockTransferRequest;
use Modules\Inventory\Http\Requests\StartStockCountRequest;
use Modules\Inventory\Http\Requests\StoreInventoryItemRequest;
use Modules\Inventory\Http\Requests\StorePurchaseOrderRequest;
use Modules\Inventory\Http\Requests\StoreSalesReturnRequest;
use Modules\Inventory\Http\Requests\StoreStockTransferRequest;
use Modules\Inventory\Http\Requests\StoreSupplierRequest;
use Modules\Inventory\Http\Requests\StoreUomConversionRequest;
use Modules\Inventory\Http\Requests\StoreUomRequest;
use Modules\Inventory\Http\Requests\StoreWarehouseBinRequest;
use Modules\Inventory\Http\Requests\StoreWarehouseRequest;
use Modules\Inventory\Http\Requests\SubmitStockCountRequest;
use Modules\Inventory\Http\Requests\ThreeWayMatchPurchaseOrderRequest;
use Modules\Inventory\Http\Requests\UpdateInventorySettingsRequest;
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
        private readonly QueryWmsAction $wmsQueries,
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

    public function updateSettings(UpdateInventorySettingsRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $settings = $this->wmsQueries->updateSettings(InventoryPayloadData::fromRequest($request->validated()));

        return response()->json(['settings' => $settings]);
    }

    public function itemLedger(Request $request, int $itemId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json($this->wmsQueries->itemLedger($itemId));
    }

    public function listBins(Request $request, int $warehouseId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'bins' => $this->wmsQueries->listBins($warehouseId),
        ]);
    }

    public function storeBin(StoreWarehouseBinRequest $request, int $warehouseId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        $data = InventoryPayloadData::fromRequest($request->validated());

        return response()->json(['bin' => $this->wms->createBin($warehouseId, $data->attributes)], 201);
    }

    public function listTransfers(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json(['transfers' => $this->wmsQueries->listTransfers()]);
    }

    public function storeTransfer(StoreStockTransferRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.transfer');

        $data = InventoryPayloadData::fromRequest($request->validated());

        try {
            $transfer = $this->transfers->createTransfer($business, $request->user(), $data->attributes, $request->ip());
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

    public function receiveTransfer(ReceiveStockTransferRequest $request, int $transferId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.transfer');

        $data = InventoryPayloadData::fromRequest($request->validated());

        try {
            $transfer = $this->transfers->receiveTransfer($business, $request->user(), $transferId, $data->attributes['items'] ?? null, $request->ip());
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

    public function threeWayMatchPurchaseOrder(ThreeWayMatchPurchaseOrderRequest $request, int $poId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        $data = InventoryPayloadData::fromRequest($request->validated());

        return response()->json($this->procurement->threeWayMatch($business, $request->user(), $poId, $data->attributes, $request->ip()));
    }

    public function listStockCounts(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'stock_counts' => $this->wmsQueries->listStockCounts(),
        ]);
    }

    public function startStockCount(StartStockCountRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.adjust_stock');

        $data = InventoryPayloadData::fromRequest($request->validated());

        return response()->json([
            'stock_count' => $this->wms->startStockCount($business, $request->user(), $data->attributes, $request->ip()),
        ], 201);
    }

    public function submitStockCount(SubmitStockCountRequest $request, int $countId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.adjust_stock');

        $data = InventoryPayloadData::fromRequest($request->validated());

        try {
            $stockCount = $this->wms->submitStockCount($countId, $data->attributes['items']);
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

        return response()->json(['lots' => $this->wmsQueries->listLots()]);
    }

    public function listSerials(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'serials' => $this->wmsQueries->listSerials(),
        ]);
    }

    public function listDeliveryNotes(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'delivery_notes' => $this->wmsQueries->listDeliveryNotes(),
        ]);
    }

    public function listSalesReturns(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json([
            'sales_returns' => $this->wmsQueries->listSalesReturns(),
        ]);
    }

    public function storeSalesReturn(StoreSalesReturnRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.edit');

        $data = InventoryPayloadData::fromRequest($request->validated());

        return response()->json([
            'sales_return' => $this->wms->createSalesReturn($business, $request->user(), $data->attributes, $request->ip()),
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

        return response()->json($this->wmsQueries->listUoms());
    }

    public function storeUom(StoreUomRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        return response()->json([
            'uom' => $this->wmsQueries->storeUom(InventoryPayloadData::fromRequest($request->validated())),
        ], 201);
    }

    public function storeUomConversion(StoreUomConversionRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.manage');

        return response()->json([
            'conversion' => $this->wmsQueries->storeUomConversion(InventoryPayloadData::fromRequest($request->validated())),
        ], 201);
    }

    public function analyticsReport(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'inventory');
        $this->authorizePermission($request, $business, 'inventory.view');

        return response()->json($this->wms->getAnalyticsReport());
    }
}
