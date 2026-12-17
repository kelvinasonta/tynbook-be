<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\CatalogItemController;
use Modules\Inventory\Http\Controllers\InventoryController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // Products & Services Catalog
    Route::get('/catalog-items', [CatalogItemController::class, 'index']);
    Route::post('/catalog-items', [CatalogItemController::class, 'store']);
    Route::put('/catalog-items/{catalogItem}', [CatalogItemController::class, 'update']);
    Route::delete('/catalog-items/{catalogItem}', [CatalogItemController::class, 'destroy']);

    // Optional Inventory & Procurement
    Route::get('/inventory/overview', [InventoryController::class, 'overview']);
    Route::get('/inventory/warehouses', [InventoryController::class, 'listWarehouses']);
    Route::post('/inventory/warehouses', [InventoryController::class, 'storeWarehouse']);
    Route::get('/inventory/suppliers', [InventoryController::class, 'listSuppliers']);
    Route::post('/inventory/suppliers', [InventoryController::class, 'storeSupplier']);
    Route::get('/inventory/items', [InventoryController::class, 'listItems']);
    Route::post('/inventory/items', [InventoryController::class, 'storeItem']);
    Route::post('/inventory/items/{itemId}/adjust', [InventoryController::class, 'adjustStock']);
    Route::get('/inventory/purchase-orders', [InventoryController::class, 'listPurchaseOrders']);
    Route::post('/inventory/purchase-orders', [InventoryController::class, 'storePurchaseOrder']);
    Route::post('/inventory/purchase-orders/{poId}/receive', [InventoryController::class, 'receivePurchaseOrder']);
    Route::post('/inventory/purchase-orders/{poId}/approve', [InventoryController::class, 'approvePurchaseOrder']);
    Route::post('/inventory/purchase-orders/{poId}/send', [InventoryController::class, 'sendPurchaseOrder']);
    Route::post('/inventory/purchase-orders/{poId}/three-way-match', [InventoryController::class, 'threeWayMatchPurchaseOrder']);
    Route::get('/inventory/settings', [InventoryController::class, 'getSettings']);
    Route::put('/inventory/settings', [InventoryController::class, 'updateSettings']);
    Route::get('/inventory/items/{itemId}/ledger', [InventoryController::class, 'itemLedger']);
    Route::get('/inventory/warehouses/{warehouseId}/bins', [InventoryController::class, 'listBins']);
    Route::post('/inventory/warehouses/{warehouseId}/bins', [InventoryController::class, 'storeBin']);
    Route::get('/inventory/transfers', [InventoryController::class, 'listTransfers']);
    Route::post('/inventory/transfers', [InventoryController::class, 'storeTransfer']);
    Route::post('/inventory/transfers/{transferId}/dispatch', [InventoryController::class, 'dispatchTransfer']);
    Route::post('/inventory/transfers/{transferId}/receive', [InventoryController::class, 'receiveTransfer']);
    Route::get('/inventory/stock-counts', [InventoryController::class, 'listStockCounts']);
    Route::post('/inventory/stock-counts', [InventoryController::class, 'startStockCount']);
    Route::post('/inventory/stock-counts/{countId}/submit', [InventoryController::class, 'submitStockCount']);
    Route::post('/inventory/stock-counts/{countId}/approve', [InventoryController::class, 'approveStockCount']);
    Route::get('/inventory/lots', [InventoryController::class, 'listLots']);
    Route::get('/inventory/serials', [InventoryController::class, 'listSerials']);
    Route::get('/inventory/delivery-notes', [InventoryController::class, 'listDeliveryNotes']);
    Route::get('/inventory/sales-returns', [InventoryController::class, 'listSalesReturns']);
    Route::post('/inventory/sales-returns', [InventoryController::class, 'storeSalesReturn']);
    Route::get('/inventory/replenishment', [InventoryController::class, 'replenishmentSuggestions']);
    Route::get('/inventory/uoms', [InventoryController::class, 'listUoms']);
    Route::post('/inventory/uoms', [InventoryController::class, 'storeUom']);
    Route::post('/inventory/uom-conversions', [InventoryController::class, 'storeUomConversion']);
    Route::get('/inventory/analytics', [InventoryController::class, 'analyticsReport']);
});
