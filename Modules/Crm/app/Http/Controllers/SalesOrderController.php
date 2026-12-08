<?php

namespace Modules\Crm\Http\Controllers;

use Modules\Crm\Actions\ConfirmSalesOrderAction;
use Modules\Crm\Actions\ConvertSalesOrderToInvoiceAction;
use Modules\Crm\Actions\CreateSalesOrderAction;
use Modules\Crm\Actions\FulfilSalesOrderAction;
use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Crm\Http\Requests\ConvertSalesOrderToInvoiceRequest;
use Modules\Crm\Http\Requests\StoreSalesOrderRequest;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Crm\Services\SalesOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SalesOrderController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly SalesOrderService $salesOrders,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.view');

        $paginator = $this->salesOrders->paginate($business, [
            'status' => $request->query('status'),
            'customer_id' => $request->query('customer_id'),
            'search' => $request->query('search', ''),
        ], $this->perPage($request));

        return response()->json([
            'sales_orders' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreSalesOrderRequest $request, CreateSalesOrderAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.create');

        $order = $action->execute($business, $request->user(), $request->validated());

        return response()->json(['sales_order' => $order], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.view');

        return response()->json($this->salesOrders->show($business, $id));
    }

    public function confirm(Request $request, int $id, ConfirmSalesOrderAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.approve');

        try {
            $order = $action->execute($business, $request->user(), $id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['sales_order' => $order]);
    }

    public function fulfil(Request $request, int $id, FulfilSalesOrderAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.edit');

        try {
            $result = $action->execute($business, $request->user(), $id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'sales_order' => $result['order'],
            'low_stock_alerts' => collect($result['low_stock_items'])->map(fn (InventoryItem $item): array => [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'quantity_on_hand' => (float) $item->quantity_on_hand,
                'reorder_level' => (float) $item->reorder_level,
            ])->values(),
        ]);
    }

    public function convertToInvoice(
        ConvertSalesOrderToInvoiceRequest $request,
        int $id,
        ConvertSalesOrderToInvoiceAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.approve');
        $this->authorizePermission($request, $business, 'invoices.create');

        try {
            $result = $action->execute($business, $request->user(), $id, $request->validated(), $request->ip());
        } catch (CreditLimitException $e) {
            return response()->json($e->toPayload(), $e->statusCode);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'sales_order' => $result['order'],
            'invoice' => $result['invoice'],
        ], 201);
    }
}
