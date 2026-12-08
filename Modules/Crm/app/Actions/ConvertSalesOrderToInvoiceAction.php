<?php

namespace Modules\Crm\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Models\Tenant\SalesOrder;
use Modules\Shared\Models\Tenant\SalesOrderItem;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Invoicing\Services\InvoiceService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ConvertSalesOrderToInvoiceAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{order: SalesOrder, invoice: Invoice}
     */
    public function execute(Business $business, User $actor, int $id, array $validated, ?string $ipAddress = null): array
    {
        if (! empty($validated['template_id'])) {
            $tpl = DocumentTemplate::findOrFail($validated['template_id']);
            abort_if($tpl->business_id !== $business->id, 404, 'Resource not found.');
        }

        $result = DB::connection('tenant')->transaction(function () use (
            $business,
            $id,
            $validated,
            $actor,
            $ipAddress
        ): array {
            $order = SalesOrder::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($order->invoice_id !== null) {
                throw new InvalidArgumentException('This sales order has already been converted to an invoice.');
            }

            if ($order->status === 'cancelled') {
                throw new InvalidArgumentException('Cancelled sales orders cannot be converted to an invoice.');
            }

            if ($order->items->isEmpty()) {
                throw new InvalidArgumentException('Cannot convert a sales order with no line items.');
            }

            $customer = Customer::findOrFail($order->customer_id);
            abort_if($customer->business_id !== $business->id, 404, 'Resource not found.');

            $issueDate = (string) ($validated['issue_date'] ?? now()->toDateString());
            $dueDate = (string) ($validated['due_date'] ?? now()->addDays(max(1, (int) ($customer->payment_terms_days ?? 14)))->toDateString());

            if ($dueDate < $issueDate) {
                throw new InvalidArgumentException('Due date must be on or after the issue date.');
            }

            $sourceQuoteId = null;
            if ($order->quote_id !== null) {
                $quote = Invoice::where('business_id', $business->id)->find($order->quote_id);
                $sourceQuoteId = $quote?->id;
            }

            $itemsPayload = $order->items->map(fn (SalesOrderItem $item): array => [
                'catalog_item_id' => $item->catalog_item_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price_kobo' => (int) $item->unit_price_kobo,
            ])->all();

            $invoice = $this->invoiceService->create($business, $customer, [
                'document_type' => Invoice::DOC_INVOICE,
                'template_id' => $validated['template_id'] ?? null,
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'discount_type' => (int) $order->discount_kobo > 0 ? 'fixed' : 'none',
                'discount_kobo' => (int) $order->discount_kobo,
                'vat_rate' => (float) $order->vat_rate,
                'lpo_number' => $validated['lpo_number'] ?? $order->order_number,
                'internal_approval_ref' => $validated['internal_approval_ref'] ?? null,
                'notes' => $validated['notes'] ?? $order->notes,
                'mark_sent' => (bool) ($validated['mark_sent'] ?? false),
                'credit_override' => (bool) ($validated['credit_override'] ?? false),
                'credit_override_reason' => $validated['credit_override_reason'] ?? null,
                'request_owner_approval' => (bool) ($validated['request_owner_approval'] ?? false),
                'source_quote_id' => $sourceQuoteId,
                'items' => $itemsPayload,
                'ip_address' => $ipAddress,
            ], $actor);

            $order->update(['invoice_id' => $invoice->id]);

            return [
                'order' => $order->fresh('items'),
                'invoice' => $invoice,
            ];
        });

        /** @var SalesOrder $order */
        $order = $result['order'];
        /** @var Invoice $invoice */
        $invoice = $result['invoice'];

        $this->audit->log($business, $actor, 'sales_order.converted_to_invoice', $invoice, [
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
        ], $ipAddress);

        $this->notifications->pulse($business, 'sales_order.converted_to_invoice', [
            'sales_order_id' => $order->id,
            'order_number' => $order->order_number,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'net_payable_kobo' => $invoice->net_payable_kobo,
        ]);

        return $result;
    }
}
