<?php

namespace Modules\Finance\Actions;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Inventory\Models\PurchaseOrder;
use Modules\Workspace\Models\Business;

class ConvertPoToBillAction
{
    public function __construct(
        private readonly CreateExpenseAction $createExpense,
    ) {}

    /**
     * @return array{expense: \Modules\Finance\Models\Expense, purchase_order: PurchaseOrder}
     */
    public function execute(Business $business, User $actor, int $poId, ?string $ip = null): array
    {
        return DB::connection('tenant')->transaction(function () use ($business, $actor, $poId, $ip): array {
            $po = PurchaseOrder::with('supplier')->whereKey($poId)->lockForUpdate()->firstOrFail();
            abort_if($po->expense_id !== null, 422, 'This purchase order is already linked to a bill.');
            abort_if($po->total_kobo < 1, 422, 'Purchase order total must be greater than ₦0.');

            $orderDate = $po->order_date?->toDateString() ?? now()->toDateString();
            $termsDays = (int) ($po->supplier?->payment_terms_days ?? 14);
            $dueDate = Carbon::parse($orderDate)->addDays($termsDays)->toDateString();

            $created = $this->createExpense->execute($business, $actor, [
                'entry_type' => 'bill',
                'title' => "Purchase Order {$po->po_number}",
                'category' => 'Suppliers & Inventory',
                'vendor_name' => $po->supplier?->name,
                'supplier_id' => $po->supplier_id,
                'amount_kobo' => $po->total_kobo,
                'tax_kobo' => 0,
                'wht_kobo' => 0,
                'wht_rate_bps' => 0,
                'expense_date' => $orderDate,
                'due_date' => $dueDate,
                'payment_method' => 'bank_transfer',
                'reference' => $po->po_number,
                'notes' => $po->notes ?: "Converted from Purchase Order {$po->po_number}",
            ], $ip);

            $po->update(['expense_id' => $created['expense']->id]);

            return [
                'expense' => $created['expense'],
                'purchase_order' => $po->fresh(['supplier', 'warehouse']),
            ];
        });
    }
}
