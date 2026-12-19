<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Invoicing\Actions\ApproveQuoteAction;
use Modules\Invoicing\Actions\BulkDeleteDraftDocumentsAction;
use Modules\Invoicing\Actions\ConvertQuoteAction;
use Modules\Invoicing\Actions\CreateQuoteAction;
use Modules\Invoicing\Actions\ImportQuotesAction;
use Modules\Invoicing\Actions\RejectQuoteAction;
use Modules\Invoicing\Actions\SendQuoteAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Invoicing\Http\Requests\ApproveQuoteRequest;
use Modules\Invoicing\Http\Requests\BulkDeleteDraftDocumentsRequest;
use Modules\Invoicing\Http\Requests\ConvertQuoteRequest;
use Modules\Invoicing\Http\Requests\RejectQuoteRequest;
use Modules\Invoicing\Http\Requests\StoreQuoteRequest;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\QuoteQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuoteController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly QuoteQueryService $quoteQuery,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'quotes.view');

        $paginator = $this->quoteQuery->paginateForBusiness(
            $business,
            is_string($request->query('document_type')) ? $request->query('document_type') : null,
            is_string($request->query('approval_status')) ? $request->query('approval_status') : null,
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'quotes' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreQuoteRequest $request, CreateQuoteAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'quotes.create');

        $validated = $request->validated();

        $customer = Customer::findOrFail($validated['customer_id']);
        $this->assertBelongsToBusiness($customer->business_id, $business);

        if (! empty($validated['template_id'])) {
            $tpl = DocumentTemplate::findOrFail($validated['template_id']);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        $quote = $action->execute($business, $customer, $request->user(), $validated, $request->ip());

        return response()->json(['quote' => $quote], 201);
    }

    public function show(Request $request, Invoice $quote): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($quote->business_id, $business);
        $this->authorizePermission($request, $business, 'quotes.view');
        $this->assertIsQuoteOrProforma($quote);

        return response()->json([
            'quote' => $this->quoteQuery->loadDetail($quote),
        ]);
    }

    public function send(Request $request, Invoice $quote, SendQuoteAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($quote->business_id, $business);
        $this->authorizePermission($request, $business, 'quotes.send');
        $this->assertIsQuoteOrProforma($quote);

        if ($quote->approval_status === Invoice::APPROVAL_REJECTED) {
            return response()->json(['message' => 'Rejected quotes cannot be sent.'], 422);
        }

        $result = $action->execute(
            $business,
            $quote,
            $request->user(),
            $request->boolean('send_email'),
            $request->input('recipient_email'),
            $request->ip(),
        );

        return response()->json($result);
    }

    public function approve(ApproveQuoteRequest $request, Invoice $quote, ApproveQuoteAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($quote->business_id, $business);
        $this->authorizePermission($request, $business, 'quotes.approve');
        $this->assertIsQuoteOrProforma($quote);

        if ($quote->approval_status === Invoice::APPROVAL_CONVERTED) {
            return response()->json(['message' => 'This document has already been converted to an invoice.'], 422);
        }

        $updated = $action->execute($business, $quote, $request->user(), $request->validated(), $request->ip());

        return response()->json(['quote' => $updated]);
    }

    public function reject(RejectQuoteRequest $request, Invoice $quote, RejectQuoteAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($quote->business_id, $business);
        $this->authorizePermission($request, $business, 'quotes.approve');
        $this->assertIsQuoteOrProforma($quote);

        if ($quote->approval_status === Invoice::APPROVAL_CONVERTED) {
            return response()->json(['message' => 'Converted quotations cannot be rejected.'], 422);
        }

        $updated = $action->execute(
            $business,
            $quote,
            $request->user(),
            $request->validated('reason'),
            $request->ip(),
        );

        return response()->json(['quote' => $updated]);
    }

    public function convert(ConvertQuoteRequest $request, Invoice $quote, ConvertQuoteAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($quote->business_id, $business);
        $this->authorizePermission($request, $business, 'quotes.send');
        $this->authorizePermission($request, $business, 'invoices.create');
        $this->assertIsQuoteOrProforma($quote);

        $validated = $request->validated();

        if (! empty($validated['template_id'])) {
            $tpl = DocumentTemplate::findOrFail($validated['template_id']);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        $result = $action->execute($business, $quote, $request->user(), $validated, $request->ip());

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json($result, 201);
    }

    public function inspectImport(Request $request, ImportQuotesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'quotes.create');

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

    public function import(Request $request, ImportQuotesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'quotes.create');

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

        return response()->json($result);
    }

    public function bulkDestroyDrafts(
        BulkDeleteDraftDocumentsRequest $request,
        BulkDeleteDraftDocumentsAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'quotes.delete');

        $result = $action->execute(
            $business,
            $request->user(),
            $request->validated('ids'),
            true,
            $request->ip(),
        );

        $msg = "Deleted {$result['deleted_count']} draft quote(s)/proforma(s).";
        if ($result['skipped_count'] > 0) {
            $msg .= " Skipped {$result['skipped_count']} sent, approved, or converted document(s).";
        }

        return response()->json([
            'message' => $msg,
            ...$result,
        ]);
    }

    private function assertIsQuoteOrProforma(Invoice $quote): void
    {
        abort_if(
            ! in_array($quote->document_type, [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true),
            422,
            'Only quotations and proforma invoices can be used on quote endpoints.'
        );
    }
}
