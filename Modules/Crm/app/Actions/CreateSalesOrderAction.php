<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Inventory\Models\InventoryItem;
use Modules\Crm\Models\SalesOrder;
use Modules\Inventory\Models\Warehouse;
use Modules\Auth\Models\User;
use Modules\Crm\Services\SalesOrderService;
use Modules\Shared\Services\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateSalesOrderAction
{
    public function __construct(
        private readonly SalesOrderService $salesOrders,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated): SalesOrder
    {
        $orderDate = (string) ($validated['order_date'] ?? now()->toDateString());
        if (! empty($validated['expected_delivery_date']) && $validated['expected_delivery_date'] < $orderDate) {
            throw ValidationException::withMessages([
                'expected_delivery_date' => ['The expected delivery date must be on or after the order date.'],
            ]);
        }

        $customer = Customer::findOrFail($validated['customer_id']);
        abort_if($customer->business_id !== $business->id, 404, 'Resource not found.');

        if (! empty($validated['quote_id'])) {
            $quote = Invoice::findOrFail($validated['quote_id']);
            abort_if($quote->business_id !== $business->id, 404, 'Resource not found.');
        }

        if (! empty($validated['warehouse_id']) && class_exists(Warehouse::class)) {
            Warehouse::findOrFail($validated['warehouse_id']);
        }

        $subtotalKobo = 0;
        $preparedItems = [];

        foreach ($validated['items'] as $raw) {
            $catalogItemId = null;
            if (! empty($raw['catalog_item_id'])) {
                $catalogItem = CatalogItem::findOrFail((int) $raw['catalog_item_id']);
                abort_if($catalogItem->business_id !== $business->id, 404, 'Resource not found.');
                $catalogItemId = $catalogItem->id;
            }

            $inventoryItemId = null;
            if (! empty($raw['inventory_item_id']) && class_exists(InventoryItem::class)) {
                $inventoryItem = InventoryItem::findOrFail((int) $raw['inventory_item_id']);
                $inventoryItemId = $inventoryItem->id;
            }

            $qty = (float) $raw['quantity'];
            $unitPriceKobo = (int) $raw['unit_price_kobo'];
            $lineTotalKobo = (int) round($qty * $unitPriceKobo);
            $subtotalKobo += $lineTotalKobo;

            $preparedItems[] = [
                'catalog_item_id' => $catalogItemId,
                'inventory_item_id' => $inventoryItemId,
                'description' => $raw['description'],
                'quantity' => $qty,
                'unit_price_kobo' => $unitPriceKobo,
                'line_total_kobo' => $lineTotalKobo,
            ];
        }

        $discountKobo = min($subtotalKobo, max(0, (int) ($validated['discount_kobo'] ?? 0)));
        $discountedSubtotalKobo = max(0, $subtotalKobo - $discountKobo);

        $defaultVat = $business->vat_registered === false ? 0.0 : (float) $business->default_vat_rate;
        $vatRate = (array_key_exists('vat_rate', $validated) && $validated['vat_rate'] !== null)
            ? (float) $validated['vat_rate']
            : $defaultVat;

        $vatKobo = Money::percentOf($discountedSubtotalKobo, $vatRate);
        $totalKobo = $discountedSubtotalKobo + $vatKobo;

        $order = DB::connection('tenant')->transaction(function () use (
            $business,
            $validated,
            $customer,
            $orderDate,
            $subtotalKobo,
            $discountKobo,
            $vatRate,
            $vatKobo,
            $totalKobo,
            $preparedItems,
            $actor
        ): SalesOrder {
            Business::whereKey($business->id)->lockForUpdate()->first();

            $order = SalesOrder::create([
                'order_number' => $this->salesOrders->nextOrderNumber(),
                'customer_id' => $customer->id,
                'quote_id' => $validated['quote_id'] ?? null,
                'order_date' => $orderDate,
                'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                'status' => 'draft',
                'subtotal_kobo' => $subtotalKobo,
                'discount_kobo' => $discountKobo,
                'vat_rate' => $vatRate,
                'vat_kobo' => $vatKobo,
                'total_kobo' => $totalKobo,
                'warehouse_id' => $validated['warehouse_id'] ?? null,
                'stock_deducted' => false,
                'created_by' => $actor->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($preparedItems as $item) {
                $order->items()->create($item);
            }

            return $order->load('items');
        });

        $order->setAttribute('customer', $customer->only(['id', 'name', 'company_name', 'email', 'phone']));

        return $order;
    }
}
