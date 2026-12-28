<?php

namespace Modules\Finance\Http\Controllers;

use Modules\Finance\Actions\ConvertExpenseToInvoiceAction;
use Modules\Finance\Actions\ConvertPoToBillAction;
use Modules\Finance\Actions\CreateExpenseAction;
use Modules\Finance\Actions\CreateVirtualAccountAction;
use Modules\Finance\Actions\DecideExpenseAction;
use Modules\Finance\Actions\DeleteExpenseAction;
use Modules\Finance\Actions\ExpenseAttachmentAction;
use Modules\Finance\Actions\ManageFinanceRecordsAction;
use Modules\Finance\Actions\ReconcileTransactionAction;
use Modules\Finance\Actions\RecordBankTransactionAction;
use Modules\Finance\Actions\RecordIncomeAction;
use Modules\Finance\Actions\RunRecurringBillAction;
use Modules\Finance\Actions\UpdateExpenseAction;
use Modules\Finance\Data\ExpenseAttachmentData;
use Modules\Finance\Data\FinancePayloadData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Finance\Http\Requests\DecideExpenseRequest;
use Modules\Finance\Http\Requests\ReconcileTransactionRequest;
use Modules\Finance\Http\Requests\StoreBankTransactionRequest;
use Modules\Finance\Http\Requests\StoreExpenseRequest;
use Modules\Finance\Http\Requests\StoreIncomeRequest;
use Modules\Finance\Http\Requests\StoreRecurringBillRequest;
use Modules\Finance\Http\Requests\StoreVirtualAccountRequest;
use Modules\Finance\Http\Requests\UpdateExpenseRequest;
use Modules\Finance\Http\Requests\UpdateRecurringBillRequest;
use Modules\Finance\Http\Requests\UploadExpenseAttachmentRequest;
use Modules\Subscription\Services\EntitlementService;
use Modules\Finance\Services\FinanceOsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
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

    private function resolveExpense(string|int $expenseId): \Modules\Finance\Models\Expense
    {
        return $this->financeOs->findExpenseOrFail($expenseId);
    }

    private function resolveRecurringBill(string|int $billId): \Modules\Finance\Models\RecurringBill
    {
        return $this->financeOs->findRecurringBillOrFail($billId);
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

    public function uploadExpenseAttachment(
        UploadExpenseAttachmentRequest $request,
        string|int $expenseId,
        ManageFinanceRecordsAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        $expense = $action->uploadExpenseAttachment(
            $business,
            $request->user(),
            $this->resolveExpense($expenseId),
            ExpenseAttachmentData::fromRequest($request->validated()),
        );

        return response()->json(['expense' => $expense]);
    }

    public function downloadExpenseAttachment(
        Request $request,
        string|int $expenseId,
        ExpenseAttachmentAction $action,
    ): StreamedResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.view');

        return $action->download($business, $request->user(), $this->resolveExpense($expenseId));
    }

    public function deleteExpenseAttachment(
        Request $request,
        string|int $expenseId,
        ExpenseAttachmentAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        $expense = $action->delete($request->user(), $this->resolveExpense($expenseId));

        return response()->json(['expense' => $expense]);
    }

    public function convertPoToBill(Request $request, int $poId, ConvertPoToBillAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        return response()->json(
            $action->execute($business, $request->user(), $poId, $request->ip()),
            201
        );
    }

    public function convertExpenseToInvoice(
        Request $request,
        int $expenseId,
        ConvertExpenseToInvoiceAction $action,
        EntitlementService $entitlements,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'invoices.create');

        if (! $entitlements->canCreateInvoice($business)) {
            $planName = (string) ($entitlements->planFor($business)['name'] ?? 'Starter');

            return response()->json([
                'message' => "Monthly invoice limit reached on your {$planName} plan. Upgrade your plan for higher limits.",
            ], 402);
        }

        $result = $action->execute($business, $request->user(), $expenseId, $request->ip());
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json($result, 201);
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

        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));
        $paginator = RecurringBill::orderByDesc('id')->paginate($perPage);

        return response()->json([
            'recurring_bills' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function storeRecurringBill(
        StoreRecurringBillRequest $request,
        EntitlementService $entitlements,
        ManageFinanceRecordsAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        if (! $entitlements->canUseRecurringInvoices($business)) {
            return response()->json([
                'message' => 'Recurring bills require the Growth or Business plan.',
                'upgrade_required' => true,
            ], 402);
        }

        $bill = $action->createRecurringBill(
            $request->user(),
            FinancePayloadData::fromRequest($request->validated()),
        );

        return response()->json(['recurring_bill' => $bill], 201);
    }

    public function updateRecurringBill(
        UpdateRecurringBillRequest $request,
        string|int $billId,
        ManageFinanceRecordsAction $action,
        \Modules\Subscription\Services\EntitlementService $entitlements,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        if (! $entitlements->canUseRecurringInvoices($business)) {
            return response()->json([
                'message' => 'Recurring billing requires the Growth/Business or Enterprise plan.',
            ], 402);
        }

        $bill = $action->updateRecurringBill(
            $this->resolveRecurringBill($billId),
            FinancePayloadData::fromRequest($request->validated()),
        );

        return response()->json(['recurring_bill' => $bill]);
    }

    public function toggleRecurringBill(
        Request $request,
        string|int $billId,
        EntitlementService $entitlements,
        RunRecurringBillAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.edit');

        if (! $entitlements->canUseRecurringInvoices($business)) {
            return response()->json([
                'message' => 'Recurring billing requires the Growth/Business or Enterprise plan.',
            ], 402);
        }

        return response()->json([
            'recurring_bill' => $action->toggle($this->resolveRecurringBill($billId)),
        ]);
    }

    public function runRecurringBill(
        Request $request,
        string|int $billId,
        RunRecurringBillAction $action,
        EntitlementService $entitlements,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.create');

        if (! $entitlements->canUseRecurringInvoices($business)) {
            return response()->json([
                'message' => 'Recurring billing requires the Growth/Business or Enterprise plan.',
            ], 402);
        }

        try {
            $result = $action->run($business, $request->user(), $this->resolveRecurringBill($billId), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function deleteRecurringBill(
        Request $request,
        string|int $billId,
        RunRecurringBillAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'finance');
        $this->authorizePermission($request, $business, 'expenses.delete');

        $action->delete($this->resolveRecurringBill($billId));

        return response()->json(['deleted' => true]);
    }
}
