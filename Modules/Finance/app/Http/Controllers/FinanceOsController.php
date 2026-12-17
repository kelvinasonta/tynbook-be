<?php

namespace Modules\Finance\Http\Controllers;

use Modules\Finance\Actions\CreateExpenseAction;
use Modules\Finance\Actions\CreateVirtualAccountAction;
use Modules\Finance\Actions\DecideExpenseAction;
use Modules\Finance\Actions\DeleteExpenseAction;
use Modules\Finance\Actions\ReconcileTransactionAction;
use Modules\Finance\Actions\RecordBankTransactionAction;
use Modules\Finance\Actions\RecordIncomeAction;
use Modules\Finance\Actions\UpdateExpenseAction;
use Modules\Invoicing\Actions\CreateInvoiceAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Finance\Http\Requests\DecideExpenseRequest;
use Modules\Finance\Http\Requests\ReconcileTransactionRequest;
use Modules\Finance\Http\Requests\StoreBankTransactionRequest;
use Modules\Finance\Http\Requests\StoreExpenseRequest;
use Modules\Finance\Http\Requests\StoreIncomeRequest;
use Modules\Finance\Http\Requests\StoreVirtualAccountRequest;
use Modules\Finance\Http\Requests\UpdateExpenseRequest;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\PurchaseOrder;
use Modules\Shared\Models\Tenant\RecurringBill;
use Modules\Subscription\Services\EntitlementService;
use Modules\Finance\Services\FinanceOsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceOsController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly FinanceOsService $financeOs,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        return response()->json($this->financeOs->overview((int) $request->user()->id));
    }

    public function listExpenses(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        $paginator = $this->financeOs->paginateExpenses(
            (string) $request->query('status', ''),
            (string) $request->query('category', ''),
            (string) $request->query('search', ''),
            $this->perPage($request),
            is_string($request->query('entry_type')) ? $request->query('entry_type') : null,
            (int) $request->user()->id,
        );

        return response()->json([
            'expenses' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeExpense(StoreExpenseRequest $request, CreateExpenseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        return response()->json(
            $action->execute($business, $request->user(), $request->validated(), $request->ip()),
            201
        );
    }

    private function resolveExpense(string|int $expenseId): Expense
    {
        $raw = trim((string) $expenseId);
        if (Str::isUuid($raw) || Str::isUlid($raw)) {
            return Expense::where('uuid', $raw)->firstOrFail();
        }

        return Expense::findOrFail((int) $raw);
    }

    private function resolveRecurringBill(string|int $billId): RecurringBill
    {
        $raw = trim((string) $billId);
        if (Str::isUuid($raw) || Str::isUlid($raw)) {
            return RecurringBill::where('uuid', $raw)->firstOrFail();
        }

        return RecurringBill::findOrFail((int) $raw);
    }

    public function decideExpense(DecideExpenseRequest $request, string|int $expenseId, DecideExpenseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.approve');
        $expense = $this->resolveExpense($expenseId);

        return response()->json([
            'expense' => $action->execute($business, (int) $expense->id, $request->user(), $request->validated(), $request->ip()),
        ]);
    }

    public function deleteExpense(Request $request, string|int $expenseId, DeleteExpenseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.delete');
        $expense = $this->resolveExpense($expenseId);

        return $action->execute($business, (int) $expense->id, $request->user(), $request->ip());
    }

    public function updateExpense(UpdateExpenseRequest $request, string|int $expenseId, UpdateExpenseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');
        $expense = $this->resolveExpense($expenseId);

        return response()->json([
            'expense' => $action->execute($business, (int) $expense->id, $request->user(), $request->validated(), $request->ip()),
        ]);
    }

    public function uploadExpenseAttachment(Request $request, string|int $expenseId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $expense = $this->resolveExpense($expenseId);
        abort_if(
            $expense->status === Expense::STATUS_DRAFT && (int) $expense->created_by !== (int) $request->user()->id,
            403,
            'This draft belongs to another team member.'
        );
        abort_if(
            in_array($expense->status, [Expense::STATUS_PAID, Expense::STATUS_REJECTED], true),
            422,
            'Cannot modify attachments on a paid or rejected record.'
        );

        /** @var UploadedFile $file */
        $file = $validated['file'];
        $storagePath = Storage::disk((string) config('filesystems.private_disk', 's3'))->putFile("tenants/{$business->id}/expense-attachments", $file);
        abort_if($storagePath === false, 500, 'Unable to store attachment.');

        if ($expense->attachment_path && Storage::disk((string) config('filesystems.private_disk', 's3'))->exists($expense->attachment_path)) {
            Storage::disk((string) config('filesystems.private_disk', 's3'))->delete($expense->attachment_path);
        }

        $expense->update([
            'attachment_path' => $storagePath,
            'attachment_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
        ]);

        return response()->json(['expense' => $expense->fresh()]);
    }

    public function downloadExpenseAttachment(Request $request, string|int $expenseId): StreamedResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        $expense = $this->resolveExpense($expenseId);
        abort_if(
            $expense->status === Expense::STATUS_DRAFT && (int) $expense->created_by !== (int) $request->user()->id,
            403,
            'This draft belongs to another team member.'
        );
        $expectedPrefix = "tenants/{$business->id}/expense-attachments/";
        abort_if(
            ! $expense->attachment_path
            || ! str_starts_with($expense->attachment_path, $expectedPrefix)
            || ! Storage::disk((string) config('filesystems.private_disk', 's3'))->exists($expense->attachment_path),
            404,
            'Attachment not found.'
        );

        $downloadName = str_replace(['"', "\r", "\n", '\\', '/'], '_', $expense->attachment_name ?: "{$expense->expense_number}.pdf");

        return Storage::disk((string) config('filesystems.private_disk', 's3'))->download(
            $expense->attachment_path,
            $downloadName,
            ['X-Content-Type-Options' => 'nosniff']
        );
    }

    public function deleteExpenseAttachment(Request $request, string|int $expenseId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        $expense = $this->resolveExpense($expenseId);
        abort_if(
            $expense->status === Expense::STATUS_DRAFT && (int) $expense->created_by !== (int) $request->user()->id,
            403,
            'This draft belongs to another team member.'
        );
        abort_if(
            in_array($expense->status, [Expense::STATUS_PAID, Expense::STATUS_REJECTED], true),
            422,
            'Cannot modify attachments on a paid or rejected record.'
        );
        if ($expense->attachment_path && Storage::disk((string) config('filesystems.private_disk', 's3'))->exists($expense->attachment_path)) {
            Storage::disk((string) config('filesystems.private_disk', 's3'))->delete($expense->attachment_path);
        }

        $expense->update([
            'attachment_path' => null,
            'attachment_name' => null,
        ]);

        return response()->json(['expense' => $expense->fresh()]);
    }

    public function convertPoToBill(Request $request, int $poId, CreateExpenseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        $po = PurchaseOrder::with('supplier')->findOrFail($poId);
        abort_if($po->expense_id !== null, 422, 'This purchase order is already linked to a bill.');
        abort_if($po->total_kobo < 1, 422, 'Purchase order total must be greater than ₦0.');

        $orderDate = $po->order_date?->toDateString() ?? now()->toDateString();
        $termsDays = (int) ($po->supplier?->payment_terms_days ?? 14);
        $dueDate = Carbon::parse($orderDate)->addDays($termsDays)->toDateString();

        $created = $action->execute($business, $request->user(), [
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
        ], $request->ip());

        $po->update(['expense_id' => $created['expense']->id]);

        return response()->json([
            'expense' => $created['expense'],
            'purchase_order' => $po->fresh(['supplier', 'warehouse']),
        ], 201);
    }

    public function convertExpenseToInvoice(
        Request $request,
        int $expenseId,
        CreateInvoiceAction $invoiceAction,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'invoices.create');

        $expense = Expense::findOrFail($expenseId);
        abort_if(! $expense->is_billable || ! $expense->customer_id, 422, 'Only billable expenses linked to a customer can be converted to an invoice.');
        abort_if($expense->billed_invoice_id !== null, 422, 'This expense has already been converted to an invoice.');

        $customer = Customer::where('business_id', $business->id)->findOrFail($expense->customer_id);
        $issueDate = now()->toDateString();
        $dueDate = now()->addDays(14)->toDateString();

        $result = $invoiceAction->execute(
            $business,
            $customer,
            $request->user(),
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
            $request->ip(),
        );

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $invoiceId = $result['invoice']['id'] ?? null;
        if ($invoiceId) {
            $expense->update(['billed_invoice_id' => $invoiceId]);
        }

        return response()->json([
            'expense' => $expense->fresh(),
            'invoice' => $result['invoice'] ?? null,
        ], 201);
    }

    public function listIncome(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        $paginator = $this->financeOs->paginateIncome(
            (string) $request->query('source', ''),
            (string) $request->query('status', ''),
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'income_entries' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeIncome(StoreIncomeRequest $request, RecordIncomeAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        return response()->json([
            'income_entry' => $action->execute($business, $request->user(), $request->validated(), $request->ip()),
        ], 201);
    }

    public function listVirtualAccounts(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        $result = $this->financeOs->paginateVirtualAccounts(
            $business,
            (string) $request->query('status', ''),
            $request->query('customer_id'),
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'virtual_accounts' => $result['items'],
            'meta' => $this->paginationMeta($result['paginator']),
        ]);
    }

    public function createVirtualAccount(StoreVirtualAccountRequest $request, CreateVirtualAccountAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        return response()->json([
            'virtual_account' => $action->execute($business, $request->user(), $request->validated(), $request->ip()),
        ], 201);
    }

    public function listBankTransactions(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        $paginator = $this->financeOs->paginateBankTransactions(
            (string) $request->query('status', ''),
            (string) $request->query('direction', ''),
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'bank_transactions' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeBankTransaction(StoreBankTransactionRequest $request, RecordBankTransactionAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        return response()->json([
            'bank_transaction' => $action->execute($business, $request->user(), $request->validated(), $request->ip()),
        ], 201);
    }

    public function reconcileTransaction(
        ReconcileTransactionRequest $request,
        int $transactionId,
        ReconcileTransactionAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        return response()->json([
            'bank_transaction' => $action->execute($business, $transactionId, $request->user(), $request->validated(), $request->ip()),
        ]);
    }

    public function listRecurringBills(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        return response()->json([
            'recurring_bills' => RecurringBill::orderByDesc('id')->get(),
        ]);
    }

    public function storeRecurringBill(Request $request, EntitlementService $entitlements): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        if (! $entitlements->canUseRecurringInvoices($business)) {
            return response()->json([
                'message' => 'Recurring bills require the Growth or Business plan.',
                'upgrade_required' => true,
            ], 402);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'category' => ['required', 'string', 'max:80'],
            'vendor_name' => ['nullable', 'string', 'max:160'],
            'amount_kobo' => ['required', 'integer', 'min:1'],
            'tax_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_rate_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'frequency' => ['required', 'in:weekly,monthly,quarterly,yearly'],
            'next_run_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $bill = RecurringBill::create([
            ...$validated,
            'tax_kobo' => (int) ($validated['tax_kobo'] ?? 0),
            'wht_kobo' => (int) ($validated['wht_kobo'] ?? 0),
            'wht_rate_bps' => (int) ($validated['wht_rate_bps'] ?? 0),
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['recurring_bill' => $bill], 201);
    }

    public function updateRecurringBill(Request $request, string|int $billId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        $bill = $this->resolveRecurringBill($billId);
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'category' => ['sometimes', 'required', 'string', 'max:80'],
            'vendor_name' => ['nullable', 'string', 'max:160'],
            'amount_kobo' => ['sometimes', 'required', 'integer', 'min:1'],
            'tax_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_rate_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'frequency' => ['sometimes', 'required', 'in:weekly,monthly,quarterly,yearly'],
            'next_run_date' => ['sometimes', 'required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $bill->update([
            ...$validated,
            'tax_kobo' => array_key_exists('tax_kobo', $validated) ? (int) ($validated['tax_kobo'] ?? 0) : $bill->tax_kobo,
            'wht_kobo' => array_key_exists('wht_kobo', $validated) ? (int) ($validated['wht_kobo'] ?? 0) : $bill->wht_kobo,
            'wht_rate_bps' => array_key_exists('wht_rate_bps', $validated) ? (int) ($validated['wht_rate_bps'] ?? 0) : $bill->wht_rate_bps,
        ]);

        return response()->json(['recurring_bill' => $bill->fresh()]);
    }

    public function toggleRecurringBill(Request $request, string|int $billId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        $bill = $this->resolveRecurringBill($billId);
        $bill->update(['is_active' => ! $bill->is_active]);

        return response()->json(['recurring_bill' => $bill->fresh()]);
    }

    public function runRecurringBill(Request $request, string|int $billId, CreateExpenseAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        $bill = $this->resolveRecurringBill($billId);
        if (! $bill->is_active) {
            return response()->json([
                'message' => 'This recurring bill schedule is paused. Resume it before generating a bill.',
            ], 422);
        }

        $runDate = now()->toDateString();

        $created = $action->execute($business, $request->user(), [
            'entry_type' => 'bill',
            'title' => $bill->title,
            'category' => $bill->category,
            'vendor_name' => $bill->vendor_name,
            'amount_kobo' => $bill->amount_kobo,
            'tax_kobo' => $bill->tax_kobo,
            'wht_kobo' => $bill->wht_kobo,
            'wht_rate_bps' => $bill->wht_rate_bps,
            'expense_date' => $runDate,
            'due_date' => $bill->next_run_date?->toDateString() ?? $runDate,
            'notes' => $bill->notes,
        ], $request->ip());

        $nextDate = Carbon::parse($bill->next_run_date ?? now());
        $nextDate = match ($bill->frequency) {
            'weekly' => $nextDate->addWeek(),
            'quarterly' => $nextDate->addMonths(3),
            'yearly' => $nextDate->addYear(),
            default => $nextDate->addMonth(),
        };

        $bill->update([
            'last_run_at' => now(),
            'next_run_date' => $nextDate->toDateString(),
        ]);

        return response()->json([
            'recurring_bill' => $bill->fresh(),
            'bill' => $created['expense'] ?? null,
        ]);
    }

    public function deleteRecurringBill(Request $request, string|int $billId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.delete');

        $bill = $this->resolveRecurringBill($billId);
        $bill->delete();

        return response()->json(['deleted' => true]);
    }
}
