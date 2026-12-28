<?php

namespace Modules\Crm\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Auth\Models\User;
use Modules\Crm\Actions\CancelSalesOrderAction;
use Modules\Crm\Actions\ConfirmSalesOrderAction;
use Modules\Crm\Actions\ConvertSalesOrderToInvoiceAction;
use Modules\Crm\Actions\CreateSalesOrderAction;
use Modules\Crm\Actions\FulfilSalesOrderAction;
use Modules\Crm\Actions\QuerySalesOrdersAction;
use Modules\Crm\Data\CrmPayloadData;
use Modules\Crm\Data\SalesOrderFilterData;
use Modules\Invoicing\Models\Invoice;
use Modules\Inventory\Models\InventoryItem;
use Modules\Crm\Models\SalesOrder;
use Modules\Crm\Models\SalesOrderItem;
use Modules\Workspace\Models\Business;

class SalesOrderService
{
    public function __construct(
        private readonly QuerySalesOrdersAction $queries,
    ) {}

    public function paginate(Business $business, SalesOrderFilterData $filter): LengthAwarePaginator
    {
        return $this->queries->paginate($business, $filter);
    }

    public function create(Business $business, User $actor, CrmPayloadData $data): SalesOrder
    {
        return app(CreateSalesOrderAction::class)->execute($business, $actor, $data->attributes);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Business $business, int $id): array
    {
        return $this->queries->show($business, $id);
    }

    public function confirm(Business $business, User $actor, int $id): SalesOrder
    {
        return app(ConfirmSalesOrderAction::class)->execute($business, $actor, $id);
    }

    public function cancel(Business $business, User $actor, int $id, ?string $ipAddress = null): SalesOrder
    {
        return app(CancelSalesOrderAction::class)->execute($business, $actor, $id, $ipAddress);
    }

    /**
     * @return array{order: SalesOrder, low_stock_items: list<InventoryItem>}
     */
    public function fulfil(Business $business, User $actor, int $id): array
    {
        return app(FulfilSalesOrderAction::class)->execute($business, $actor, $id);
    }

    /**
     * @return array{order: SalesOrder, invoice: Invoice}
     */
    public function convertToInvoice(Business $business, User $actor, int $id, CrmPayloadData $data, ?string $ipAddress = null): array
    {
        return app(ConvertSalesOrderToInvoiceAction::class)->execute($business, $actor, $id, $data->attributes, $ipAddress);
    }

    public function resolveLockedInventoryItem(SalesOrderItem $item, ?int $warehouseId): ?InventoryItem
    {
        return $this->queries->resolveLockedInventoryItem($item, $warehouseId);
    }

    public function nextOrderNumber(): string
    {
        return $this->queries->nextOrderNumber();
    }
}
