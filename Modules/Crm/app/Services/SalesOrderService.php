<?php

namespace Modules\Crm\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Models\Tenant\InventoryItem;
use Modules\Shared\Models\Tenant\SalesOrder;
use Modules\Shared\Models\Tenant\SalesOrderItem;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SalesOrderService
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(Business $business, array $filters, int $perPage): LengthAwarePaginator
    {
        $status = $filters['status'] ?? null;
        $customerId = $filters['customer_id'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));

        $pattern = $search !== '' ? '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%' : null;
        $matchingCustomerIds = null;
        if ($pattern !== null) {
            $matchingCustomerIds = Customer::where('business_id', $business->id)
                ->where(function ($q) use ($pattern): void {
                    $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                })
                ->pluck('id')
                ->all();
        }

        $paginator = SalesOrder::query()
            ->with('items')
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($customerId !== null && $customerId !== '', fn ($q) => $q->where('customer_id', (int) $customerId))
            ->when($pattern !== null, function ($q) use ($pattern, $matchingCustomerIds): void {
                $q->where(function ($sub) use ($pattern, $matchingCustomerIds): void {
                    $sub->whereRaw("LOWER(order_number) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(notes, '')) LIKE ? ESCAPE '!'", [$pattern]);
                    if (! empty($matchingCustomerIds)) {
                        $sub->orWhereIn('customer_id', $matchingCustomerIds);
                    }
                });
            })
            ->latest('order_date')
            ->latest('id')
            ->paginate($perPage);

        $items = collect($paginator->items());

        $customerIds = $items
            ->pluck('customer_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $customersById = $customerIds !== []
            ? Customer::where('business_id', $business->id)
                ->whereIn('id', $customerIds)
                ->get(['id', 'uuid', 'name', 'company_name', 'email', 'phone'])
                ->keyBy('id')
            : collect();

        $invoiceIds = $items
            ->pluck('invoice_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $invoicesById = $invoiceIds !== []
            ? Invoice::where('business_id', $business->id)
                ->whereIn('id', $invoiceIds)
                ->get(['id', 'uuid', 'invoice_number', 'status', 'net_payable_kobo'])
                ->keyBy('id')
            : collect();

        $paginator->through(function (SalesOrder $order) use ($customersById, $invoicesById): SalesOrder {
            if ($customersById->has($order->customer_id)) {
                $order->setAttribute('customer', $customersById->get($order->customer_id));
            }

            $invoice = $order->invoice_id ? $invoicesById->get($order->invoice_id) : null;
            $order->setAttribute('invoice_uuid', $invoice?->uuid);
            $order->setAttribute('invoice', $invoice);

            return $order;
        });

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Business $business, int $id): array
    {
        $order = SalesOrder::with('items')->findOrFail($id);

        $customer = Customer::where('business_id', $business->id)
            ->find($order->customer_id, ['id', 'uuid', 'name', 'company_name', 'email', 'phone', 'address']);
        $invoice = $order->invoice_id
            ? Invoice::where('business_id', $business->id)->find($order->invoice_id, ['id', 'uuid', 'invoice_number', 'status', 'net_payable_kobo'])
            : null;

        $order->setAttribute('invoice_uuid', $invoice?->uuid);
        $order->setAttribute('invoice', $invoice);

        return [
            'sales_order' => $order,
            'customer' => $customer,
            'invoice' => $invoice,
        ];
    }

    public function resolveLockedInventoryItem(SalesOrderItem $item, ?int $warehouseId): ?InventoryItem
    {
        if ($item->inventory_item_id !== null) {
            return InventoryItem::whereKey($item->inventory_item_id)
                ->lockForUpdate()
                ->first();
        }

        if ($item->catalog_item_id !== null) {
            return InventoryItem::where('catalog_item_id', $item->catalog_item_id)
                ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
                ->orderByDesc('quantity_on_hand')
                ->lockForUpdate()
                ->first();
        }

        return null;
    }

    public function nextOrderNumber(): string
    {
        $year = now()->format('Y');
        $pattern = "SO-{$year}-%";

        $existingNumbers = SalesOrder::where('order_number', 'like', $pattern)
            ->pluck('order_number');

        $maxSeq = 0;
        foreach ($existingNumbers as $num) {
            if (preg_match('/-(\d+)$/', (string) $num, $matches)) {
                $maxSeq = max($maxSeq, (int) $matches[1]);
            }
        }

        return sprintf('SO-%s-%04d', $year, $maxSeq + 1);
    }
}
