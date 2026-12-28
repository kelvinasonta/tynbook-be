<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Crm\Data\CrmPayloadData;
use Modules\Crm\Data\SalesOrderFilterData;
use Modules\Crm\Http\Requests\ConvertSalesOrderToInvoiceRequest;
use Modules\Crm\Http\Requests\StoreSalesOrderRequest;
use Modules\Crm\Services\SalesOrderService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;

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

        $paginator = $this->salesOrders->paginate($business, new SalesOrderFilterData(
            status: is_string($request->query('status')) ? $request->query('status') : null,
            customerId: is_scalar($request->query('customer_id')) ? (string) $request->query('customer_id') : null,
            search: (string) $request->query('search', ''),
            perPage: $this->perPage($request),
        ));

        return response()->json([
            'sales_orders' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreSalesOrderRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.create');

        $order = $this->salesOrders->create(
            $business,
            $request->user(),
            CrmPayloadData::fromRequest($request->validated()),
        );

        return response()->json(['sales_order' => $order], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.view');

        return response()->json($this->salesOrders->show($business, $id));
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.approve');

        try {
            $order = $this->salesOrders->confirm($business, $request->user(), $id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['sales_order' => $order]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.edit');

        try {
            $order = $this->salesOrders->cancel($business, $request->user(), $id, $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['sales_order' => $order]);
    }

    public function fulfil(Request $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.edit');

        try {
            $result = $this->salesOrders->fulfil($business, $request->user(), $id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'sales_order' => $result['order'],
            'low_stock_alerts' => collect($result['low_stock_items'])->map(fn ($item): array => [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'quantity_on_hand' => (float) $item->quantity_on_hand,
                'reorder_level' => (float) $item->reorder_level,
            ])->values(),
        ]);
    }

    public function convertToInvoice(ConvertSalesOrderToInvoiceRequest $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'sales_orders');
        $this->authorizePermission($request, $business, 'orders.approve');
        $this->authorizePermission($request, $business, 'invoices.create');

        try {
            $result = $this->salesOrders->convertToInvoice(
                $business,
                $request->user(),
                $id,
                CrmPayloadData::fromRequest($request->validated()),
                $request->ip(),
            );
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
