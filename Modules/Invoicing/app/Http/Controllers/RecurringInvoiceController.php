<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Invoicing\Actions\CreateRecurringInvoiceAction;
use Modules\Invoicing\Actions\ImportRecurringInvoicesAction;
use Modules\Invoicing\Actions\UpdateRecurringInvoiceAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Invoicing\Http\Requests\StoreRecurringInvoiceRequest;
use Modules\Invoicing\Http\Requests\UpdateRecurringInvoiceRequest;
use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Invoicing\Services\RecurringInvoiceQueryService;
use Modules\Invoicing\Services\RecurringInvoiceService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RecurringInvoiceController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly RecurringInvoiceQueryService $recurringQuery,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.view');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        $result = $this->recurringQuery->paginateWithSummary(
            $business,
            is_string($request->query('status')) ? $request->query('status') : null,
            is_string($request->query('frequency')) ? $request->query('frequency') : null,
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'recurring_invoices' => $result['paginator']->items(),
            'meta' => $this->paginationMeta($result['paginator']),
            'summary' => $result['summary'],
        ]);
    }

    public function store(StoreRecurringInvoiceRequest $request, CreateRecurringInvoiceAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        $validated = $request->validated();

        $customer = Customer::findOrFail($validated['customer_id']);
        $this->assertBelongsToBusiness($customer->business_id, $business);

        if (! empty($validated['template_id'])) {
            $tpl = DocumentTemplate::findOrFail($validated['template_id']);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        $this->assertItemCatalogOwnership($business, $validated['items']);

        $schedule = $action->execute($business, $customer, $request->user(), $validated, $request->ip());

        return response()->json([
            'recurring_invoice' => $schedule,
        ], 201);
    }

    public function show(Request $request, RecurringInvoice $recurringInvoice): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.view');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        return response()->json([
            'recurring_invoice' => $this->recurringQuery->loadDetail($recurringInvoice),
        ]);
    }

    public function update(
        UpdateRecurringInvoiceRequest $request,
        RecurringInvoice $recurringInvoice,
        UpdateRecurringInvoiceAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'invoices.create']);

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        if (in_array($recurringInvoice->status, [RecurringInvoice::STATUS_CANCELLED, RecurringInvoice::STATUS_COMPLETED], true)) {
            return response()->json([
                'message' => 'Cancelled or completed recurring schedules cannot be edited.',
            ], 422);
        }

        $validated = $request->validated();

        if (isset($validated['customer_id'])) {
            $customer = Customer::findOrFail($validated['customer_id']);
            $this->assertBelongsToBusiness($customer->business_id, $business);
        }

        if (! empty($validated['template_id'])) {
            $tpl = DocumentTemplate::findOrFail($validated['template_id']);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        if (isset($validated['items'])) {
            $this->assertItemCatalogOwnership($business, $validated['items']);
        }

        try {
            $updated = $action->execute($business, $recurringInvoice, $request->user(), $validated, $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'recurring_invoice' => $updated,
        ]);
    }

    public function pause(
        Request $request,
        RecurringInvoice $recurringInvoice,
        RecurringInvoiceService $service
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'invoices.create']);

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        try {
            $updated = $service->pause($recurringInvoice, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'recurring_invoice' => $service->hydrateComputed($updated),
        ]);
    }

    public function resume(
        Request $request,
        RecurringInvoice $recurringInvoice,
        RecurringInvoiceService $service
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'invoices.create']);

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        try {
            $updated = $service->resume($recurringInvoice, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'recurring_invoice' => $service->hydrateComputed($updated),
        ]);
    }

    public function cancel(
        Request $request,
        RecurringInvoice $recurringInvoice,
        RecurringInvoiceService $service
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'invoices.delete']);

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        try {
            $updated = $service->cancel($recurringInvoice, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'recurring_invoice' => $service->hydrateComputed($updated),
        ]);
    }

    public function generateNow(
        Request $request,
        RecurringInvoice $recurringInvoice,
        RecurringInvoiceService $service
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.create');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        if ($recurringInvoice->status !== RecurringInvoice::STATUS_ACTIVE) {
            return response()->json([
                'message' => 'Only active recurring schedules can generate an invoice.',
            ], 422);
        }

        $rawFrontendUrl = $request->input('frontend_url');
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl(is_string($rawFrontendUrl) ? $rawFrontendUrl : null);
        $invoice = $service->generateNextInvoice($recurringInvoice, $request->user(), $frontendUrl, forceNow: true);
        $freshSchedule = $recurringInvoice->fresh(['customer:id,uuid,name,company_name,email,phone', 'template:id,uuid,name,type,style']);

        if (! $invoice) {
            return response()->json([
                'message' => $freshSchedule?->last_error ?: 'Unable to generate invoice for this recurring schedule.',
                'recurring_invoice' => $freshSchedule ? $service->hydrateComputed($freshSchedule) : null,
            ], 422);
        }

        return response()->json([
            'invoice' => $invoice,
            'recurring_invoice' => $freshSchedule ? $service->hydrateComputed($freshSchedule) : null,
        ], 201);
    }

    public function history(Request $request, RecurringInvoice $recurringInvoice): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($recurringInvoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.view');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        $result = $this->recurringQuery->paginateHistory($recurringInvoice, $this->perPage($request));

        return response()->json([
            'recurring_invoice' => $result['recurring_invoice'],
            'invoices' => $result['paginator']->items(),
            'meta' => $this->paginationMeta($result['paginator']),
        ]);
    }

    public function inspectImport(Request $request, ImportRecurringInvoicesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'extensions:csv,txt,tsv,xlsx', 'max:5120'],
            'encoding' => ['nullable', 'string', 'in:auto,UTF-8,Windows-1252,ISO-8859-1,UTF-16LE'],
            'sheet' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(
            $action->inspect(
                $request->file('file'),
                (string) ($validated['encoding'] ?? 'auto'),
                $validated['sheet'] ?? null,
            )
        );
    }

    public function import(Request $request, ImportRecurringInvoicesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');

        if ($denied = $this->recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'extensions:csv,txt,tsv,xlsx', 'max:5120'],
            'encoding' => ['nullable', 'string', 'in:auto,UTF-8,Windows-1252,ISO-8859-1,UTF-16LE'],
            'sheet' => ['nullable', 'string', 'max:255'],
            'field_map' => ['nullable', 'string', 'max:10000'],
        ]);

        $rawMap = $validated['field_map'] ?? null;
        $fieldMap = is_string($rawMap) && $rawMap !== '' ? json_decode($rawMap, true) : null;

        $result = $action->execute(
            $business,
            $request->user(),
            $request->file('file'),
            $request->ip(),
            (string) ($validated['encoding'] ?? 'auto'),
            is_array($fieldMap) ? $fieldMap : null,
            $validated['sheet'] ?? null,
        );

        if ($result['imported_count'] === 0 && $result['skipped_count'] === 0 && $result['errors'] !== []) {
            return response()->json([
                'message' => $result['errors'][0],
                ...$result,
            ], 422);
        }

        return response()->json([
            'message' => "Imported {$result['imported_count']} recurring schedule(s).",
            ...$result,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function assertItemCatalogOwnership(Business $business, array $items): void
    {
        foreach ($items as $item) {
            if (! empty($item['catalog_item_id'])) {
                $catalogItem = CatalogItem::findOrFail((int) $item['catalog_item_id']);
                $this->assertBelongsToBusiness($catalogItem->business_id, $business);
            }
        }
    }
}
