<?php

namespace Modules\Inventory\Http\Controllers;

use Modules\Inventory\Actions\CreateCatalogItemAction;
use Modules\Inventory\Actions\DeleteCatalogItemAction;
use Modules\Inventory\Actions\UpdateCatalogItemAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Inventory\Http\Requests\StoreCatalogItemRequest;
use Modules\Inventory\Http\Requests\UpdateCatalogItemRequest;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Inventory\Services\CatalogItemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogItemController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly CatalogItemService $catalogService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.view', 'quotes.view']);

        $items = $this->catalogService->listForBusiness(
            $business,
            $request->boolean('active_only'),
            $request->query('type'),
            (string) $request->query('search', ''),
        );

        return response()->json(['catalog_items' => $items]);
    }

    public function store(StoreCatalogItemRequest $request, CreateCatalogItemAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.create', 'quotes.create', 'settings.edit']);

        $item = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['catalog_item' => $item], 201);
    }

    public function update(UpdateCatalogItemRequest $request, CatalogItem $catalogItem, UpdateCatalogItemAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($catalogItem->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'quotes.edit', 'settings.edit']);

        $updated = $action->execute($business, $catalogItem, $request->user(), $request->validated(), $request->ip());

        return response()->json(['catalog_item' => $updated]);
    }

    public function destroy(Request $request, CatalogItem $catalogItem, DeleteCatalogItemAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($catalogItem->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.delete', 'settings.edit']);

        $action->execute($business, $catalogItem, $request->user(), $request->ip());

        return response()->json(['message' => 'Catalog item deleted.']);
    }
}
