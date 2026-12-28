<?php

namespace Modules\Finance\Actions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Finance\Models\Expense;
use Modules\Shared\Contracts\InvoiceCreatorContract;
use Modules\Workspace\Models\Business;

class ConvertExpenseToInvoiceAction
{
    public function __construct(
        private readonly ?InvoiceCreatorContract $createInvoice = null,
    ) {}

    /**
     * @return JsonResponse|array{expense: Expense, invoice: mixed}
     */
    public function execute(Business $business, User $actor, int $expenseId, ?string $ip = null): JsonResponse|array
    {
        $invoiceCreator = $this->createInvoice
            ?? (app()->bound(InvoiceCreatorContract::class) ? app(InvoiceCreatorContract::class) : null);
        abort_if(! $invoiceCreator, 422, 'Invoicing module is not enabled.');

        return DB::connection('tenant')->transaction(function () use ($business, $actor, $expenseId, $ip, $invoiceCreator): JsonResponse|array {
            $expense = Expense::whereKey($expenseId)->lockForUpdate()->firstOrFail();
            abort_if(! $expense->is_billable || ! $expense->customer_id, 422, 'Only billable expenses linked to a customer can be converted to an invoice.');
            abort_if($expense->billed_invoice_id !== null, 422, 'This expense has already been converted to an invoice.');

            $customer = Customer::where('business_id', $business->id)->findOrFail($expense->customer_id);
            $issueDate = now()->toDateString();
            $dueDate = now()->addDays(14)->toDateString();

            $result = $invoiceCreator->execute(
                $business,
                $customer,
                $actor,
                [
                    'issue_date' => $issueDate,
                    'due_date' => $dueDate,
                    'notes' => "Reimbursable expense {$expense->expense_number}: {$expense->title}",
                    'items' => [
                        [
                            'description' => $expense->title,
                            'quantity' => 1,
                            'unit_price_kobo' => $expense->amount_kobo,
                            'tax_treatment' => $expense->tax_kobo > 0 ? 'taxable' : 'exempt',
                        ],
                    ],
                ],
                false,
                $ip,
            );

            if ($result instanceof JsonResponse) {
                return $result;
            }

            $invoiceId = $result['invoice']['id'] ?? null;
            if ($invoiceId) {
                $expense->update(['billed_invoice_id' => $invoiceId]);
            }

            return [
                'expense' => $expense->fresh(),
                'invoice' => $result['invoice'] ?? null,
            ];
        });
    }
}
