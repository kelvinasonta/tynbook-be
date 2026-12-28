<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Invoicing\Actions\BulkDeleteDraftDocumentsAction;
use Modules\Invoicing\Actions\CreateInvoiceAction;
use Modules\Invoicing\Actions\CreateRecurringInvoiceAction;
use Modules\Invoicing\Actions\EmailInvoiceAction;
use Modules\Invoicing\Actions\ImportInvoicesAction;
use Modules\Invoicing\Actions\RecordWhtCreditNoteAction;
use Modules\Invoicing\Actions\RegenerateInvoiceLinkAction;
use Modules\Invoicing\Actions\SendInvoiceAction;
use Modules\Invoicing\Actions\SendInvoiceWhatsappLinkAction;
use Modules\Invoicing\Actions\SetInvoiceTemplateAction;
use Modules\Invoicing\Actions\UpdateInvoiceAction;
use Modules\Invoicing\Actions\UpdateInvoiceDisputeAction;
use Modules\Invoicing\Actions\VoidInvoiceAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Invoicing\Http\Requests\ApplyLateFeeRequest;
use Modules\Invoicing\Http\Requests\BulkDeleteDraftDocumentsRequest;
use Modules\Invoicing\Http\Requests\CreditApproveInvoiceRequest;
use Modules\Invoicing\Http\Requests\CreditRejectInvoiceRequest;
use Modules\Invoicing\Http\Requests\DisputeInvoiceRequest;
use Modules\Invoicing\Http\Requests\EmailInvoiceRequest;
use Modules\Invoicing\Http\Requests\RecordWhtCreditNoteRequest;
use Modules\Invoicing\Http\Requests\SendInvoiceRequest;
use Modules\Invoicing\Http\Requests\SetInvoiceTemplateRequest;
use Modules\Invoicing\Http\Requests\StoreInvoiceRequest;
use Modules\Invoicing\Http\Requests\UpdateDraftPaymentTermsRequest;
use Modules\Invoicing\Http\Requests\UpdateInvoiceRequest;
use Modules\Invoicing\Http\Requests\UpdatePaymentTermsSettingsRequest;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\AuditLogger;
use Modules\Customers\Services\CreditLimitService;
use Modules\Invoicing\Services\EInvoiceService;
use Modules\Invoicing\Services\RecurringInvoiceQueryService;
use Modules\Subscription\Services\EntitlementService;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Invoicing\Services\PaymentTermsAdjustmentService;
use Modules\Invoicing\Services\InvoiceExportService;
use Modules\Invoicing\Services\InvoiceQueryService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly InvoiceQueryService $invoiceQuery,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $status = $request->query('status');
        $docType = $request->query('document_type', Invoice::DOC_INVOICE);
        $creditApprovalStatus = $request->query('credit_approval_status');
        $this->authorizeAnyPermission(
            $request,
            $business,
            $status === 'draft' || in_array($docType, [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)
                ? ['quotes.view', 'invoices.view']
                : ['invoices.view']
        );

        $paginator = $this->invoiceQuery->paginateForBusiness(
            $business,
            is_string($docType) ? $docType : null,
            is_string($status) ? $status : null,
            is_string($creditApprovalStatus) ? $creditApprovalStatus : null,
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'invoices' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(
        StoreInvoiceRequest $request,
        EntitlementService $entitlements,
        CreateInvoiceAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $validated = $request->validated();

        $requestedType = (string) ($validated['document_type'] ?? Invoice::DOC_INVOICE);
        $isQuote = in_array($requestedType, [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true);

        if ($isQuote) {
            $this->authorizePermission($request, $business, 'quotes.create');
        } elseif (! empty($validated['mark_sent'])) {
            $this->authorizePermission($request, $business, 'invoices.create');
        } else {
            $this->authorizeAnyPermission($request, $business, ['invoices.create', 'quotes.create']);
        }

        if (! $isQuote && ! $entitlements->canCreateInvoice($business)) {
            $planName = (string) ($entitlements->planFor($business)['name'] ?? 'Starter');

            return response()->json([
                'message' => "Monthly invoice limit reached on your {$planName} plan. Upgrade your plan for higher limits.",
            ], 402);
        }

        $customer = Customer::findOrFail($validated['customer_id']);
        $this->assertBelongsToBusiness($customer->business_id, $business);

        if (! empty($validated['template_id'])) {
            $tpl = DocumentTemplate::findOrFail($validated['template_id']);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        $result = $action->execute($business, $customer, $request->user(), $validated, $isQuote, $request->ip());

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json($result, 201);
    }

    public function show(Request $request, Invoice $invoice): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $isQuoteDoc = $invoice->document_type !== Invoice::DOC_INVOICE;
        $this->authorizeAnyPermission(
            $request,
            $business,
            $isQuoteDoc ? ['quotes.view', 'invoices.view'] : ['invoices.view']
        );

        return response()->json(
            $this->invoiceQuery->loadDetailWithApprovals($business, $invoice, $request->user())
        );
    }

    public function update(UpdateInvoiceRequest $request, Invoice $invoice, UpdateInvoiceAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        if ($invoice->status === Invoice::STATUS_PAID || $invoice->status === Invoice::STATUS_VOID) {
            return response()->json(['message' => 'Cannot edit a paid or voided invoice.'], 422);
        }

        try {
            $updated = $action->execute($business, $invoice, $request->user(), $request->validated(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'invoice' => $updated,
        ]);
    }

    public function setTemplate(
        SetInvoiceTemplateRequest $request,
        Invoice $invoice,
        SetInvoiceTemplateAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'templates.view']);

        $templateId = $request->validated('template_id');
        if (! empty($templateId)) {
            $tpl = DocumentTemplate::findOrFail($templateId);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        return response()->json([
            'invoice' => $action->execute($business, $invoice, $request->user(), $templateId, $request->ip()),
        ]);
    }

    public function pdf(Request $request, Invoice $invoice): Response
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $isQuoteDoc = $invoice->document_type !== Invoice::DOC_INVOICE;
        $this->authorizeAnyPermission(
            $request,
            $business,
            $isQuoteDoc ? ['quotes.view', 'invoices.view'] : ['invoices.view']
        );

        $template = null;
        if ($request->filled('template_id')) {
            $template = DocumentTemplate::findOrFail($request->integer('template_id'));
            $this->assertBelongsToBusiness($template->business_id, $business);
        }

        $pdf = $this->invoiceQuery->generatePdf($invoice, $template);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$pdf['filename']}\"",
        ]);
    }

    public function send(SendInvoiceRequest $request, Invoice $invoice, SendInvoiceAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $isQuoteDoc = $invoice->document_type !== Invoice::DOC_INVOICE;
        $this->authorizeAnyPermission(
            $request,
            $business,
            $isQuoteDoc ? ['quotes.send', 'invoices.send'] : ['invoices.send']
        );

        $result = $action->execute($business, $invoice, $request->user(), $request->validated(), $request->ip());

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['invoice' => $result]);
    }

    public function void(Request $request, Invoice $invoice, VoidInvoiceAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.delete');

        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            return response()->json(['message' => 'Only formal invoices can be voided via this endpoint.'], 422);
        }

        $result = $action->execute($business, $invoice, $request->user(), $request->ip());

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['invoice' => $result]);
    }

    public function dispute(
        DisputeInvoiceRequest $request,
        Invoice $invoice,
        UpdateInvoiceDisputeAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        $validated = $request->validated();

        return response()->json([
            'invoice' => $action->execute(
                $business,
                $invoice,
                $request->user(),
                (bool) $validated['is_disputed'],
                $validated['dispute_reason'] ?? null,
                $request->ip(),
            ),
        ]);
    }

    public function setChaserPause(Request $request, Invoice $invoice): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        $validated = $request->validate([
            'chaser_paused' => ['required', 'boolean'],
        ]);

        $invoice->update(['chaser_paused' => (bool) $validated['chaser_paused']]);

        return response()->json([
            'invoice' => $invoice->fresh([
                'customer',
                'template',
                'items',
                'payments.receipt',
                'chaserLogs.rule',
            ]),
        ]);
    }

    public function setSchedule(Request $request, Invoice $invoice, AuditLogger $audit): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.send', 'invoices.edit']);

        if ($invoice->document_type !== Invoice::DOC_INVOICE || $invoice->status !== Invoice::STATUS_DRAFT) {
            return response()->json([
                'message' => 'Only draft invoices can be scheduled or rescheduled.',
            ], 422);
        }

        $validated = $request->validate([
            'scheduled_send_at' => ['nullable', 'date', 'after:now'],
        ]);

        $scheduledAt = ! empty($validated['scheduled_send_at'])
            ? \Carbon\Carbon::parse((string) $validated['scheduled_send_at'])->utc()
            : null;

        $invoice->update(['scheduled_send_at' => $scheduledAt]);

        $audit->log(
            $business,
            $request->user(),
            $scheduledAt ? 'invoice.scheduled' : 'invoice.schedule_cancelled',
            $invoice,
            [
                'invoice_number' => $invoice->invoice_number,
                'scheduled_send_at' => $scheduledAt?->toIso8601String(),
            ],
            $request->ip()
        );

        return response()->json([
            'invoice' => $invoice->fresh([
                'customer',
                'template',
                'items',
                'payments.receipt',
                'chaserLogs.rule',
            ]),
        ]);
    }

    public function whtCreditNote(
        RecordWhtCreditNoteRequest $request,
        Invoice $invoice,
        RecordWhtCreditNoteAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        return response()->json([
            'invoice' => $action->execute(
                $business,
                $invoice,
                $request->user(),
                $request->validated('wht_credit_note_number'),
                $request->ip(),
            ),
        ]);
    }

    public function export(
        Request $request,
        InvoiceExportService $exportService,
        EntitlementService $entitlements
    ): StreamedResponse|BinaryFileResponse|JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.export', 'reports.export']);

        if (! $entitlements->canExportCsv($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Excel & CSV exports are available on Business and Enterprise plans.',
            ], 402);
        }

        $validated = $request->validate([
            'format' => ['nullable', 'in:csv,xlsx'],
            'status' => ['nullable', 'in:all,draft,sent,partial,paid,overdue,void'],
            'search' => ['nullable', 'string', 'max:120'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'in:newest,due_asc,balance_desc,invoice_asc'],
        ]);

        return $exportService->export($business, $request->user(), $validated, $request->ip());
    }

    public function inspectImport(Request $request, ImportInvoicesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');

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

    public function import(Request $request, ImportInvoicesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');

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
            'message' => "Imported {$result['imported_count']} invoice(s).",
            ...$result,
        ]);
    }

    public function exportCsv(Request $request, EntitlementService $entitlements): StreamedResponse|JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.export', 'reports.export']);

        if (! $entitlements->canExportCsv($business)) {
            return response()->json([
                'message' => 'CSV export is available on the Growth/Business and Enterprise plans.',
            ], 402);
        }

        return $this->invoiceQuery->streamCsvExport($business);
    }

    public function whatsappLink(
        Request $request,
        Invoice $invoice,
        SendInvoiceWhatsappLinkAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.send');

        return response()->json(
            $action->execute(
                $business,
                $invoice,
                $request->has('frontend_url') ? (string) $request->input('frontend_url', '') : null,
                $request->has('message') ? (string) $request->input('message') : null,
            )
        );
    }

    public function email(EmailInvoiceRequest $request, Invoice $invoice, EmailInvoiceAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $isQuoteDoc = $invoice->document_type !== Invoice::DOC_INVOICE;
        $this->authorizeAnyPermission(
            $request,
            $business,
            $isQuoteDoc ? ['quotes.send', 'invoices.send'] : ['invoices.send']
        );

        if ($invoice->status === Invoice::STATUS_VOID || $invoice->credit_approval_status === Invoice::CREDIT_REJECTED) {
            return response()->json(['message' => 'Cannot email a voided document.'], 422);
        }

        if ($invoice->credit_approval_status === Invoice::CREDIT_PENDING) {
            return response()->json(['message' => 'Cannot email an invoice that is awaiting owner credit-limit approval.'], 422);
        }

        $result = $action->execute($business, $invoice, $request->user(), $request->validated(), $request->ip());

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json($result);
    }

    public function regenerateLink(
        Request $request,
        Invoice $invoice,
        RegenerateInvoiceLinkAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $isQuoteDoc = $invoice->document_type !== Invoice::DOC_INVOICE;
        $this->authorizeAnyPermission(
            $request,
            $business,
            $isQuoteDoc ? ['quotes.edit', 'invoices.edit'] : ['invoices.edit']
        );

        return response()->json([
            'invoice' => $action->execute($business, $invoice, $request->user(), $request->ip()),
        ]);
    }

    public function creditApprove(
        CreditApproveInvoiceRequest $request,
        Invoice $invoice,
        InvoiceService $invoiceService,
        CreditLimitService $creditLimits
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->roleInBusiness($request, $business);

        abort_if(
            ! $creditLimits->isOwner($business, $request->user()),
            403,
            'Only the organization owner can approve credit-limit exceptions.'
        );

        $validated = $request->validated();

        try {
            $updated = $invoiceService->approveHeldCreditInvoice(
                $invoice,
                $request->user(),
                $validated['note'] ?? null,
                array_key_exists('mark_sent', $validated) ? (bool) $validated['mark_sent'] : true,
                $request->ip()
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['invoice' => $updated]);
    }

    public function creditReject(
        CreditRejectInvoiceRequest $request,
        Invoice $invoice,
        InvoiceService $invoiceService,
        CreditLimitService $creditLimits
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->roleInBusiness($request, $business);

        abort_if(
            ! $creditLimits->isOwner($business, $request->user()),
            403,
            'Only the organization owner can reject credit-limit exceptions.'
        );

        try {
            $updated = $invoiceService->rejectHeldCreditInvoice(
                $invoice,
                $request->user(),
                $request->validated('reason'),
                $request->ip()
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['invoice' => $updated]);
    }

    public function einvoice(Request $request, Invoice $invoice, EInvoiceService $einvoices): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.view', 'reports.view']);

        $rawFrontendUrl = $request->query('frontend_url');
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl(is_string($rawFrontendUrl) ? $rawFrontendUrl : null);

        return response()->json([
            'readiness' => $einvoices->checkReadiness($invoice),
            'payload_preview' => $invoice->einvoice_payload ?? $einvoices->buildPayload($invoice, $frontendUrl),
        ]);
    }

    public function prepareEinvoice(Request $request, Invoice $invoice, EInvoiceService $einvoices): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.edit', 'settings.manage']);

        $rawFrontendUrl = $request->input('frontend_url');
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl(is_string($rawFrontendUrl) ? $rawFrontendUrl : null);

        try {
            $updated = $einvoices->preparePayload(
                $invoice,
                $request->user(),
                $frontendUrl,
                $request->ip()
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'invoice' => $updated,
            'readiness' => $einvoices->checkReadiness($updated),
            'payload_preview' => $updated->einvoice_payload,
        ]);
    }

    public function submitEinvoice(Request $request, Invoice $invoice, EInvoiceService $einvoices): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.send', 'settings.manage']);

        $rawFrontendUrl = $request->input('frontend_url');
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl(is_string($rawFrontendUrl) ? $rawFrontendUrl : null);

        try {
            $updated = $einvoices->submitToConfiguredEndpoint(
                $invoice,
                $request->user(),
                $frontendUrl,
                $request->ip()
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'readiness' => $einvoices->checkReadiness($invoice->fresh()),
            ], 422);
        }

        return response()->json([
            'invoice' => $updated,
            'readiness' => $einvoices->checkReadiness($updated),
        ]);
    }

    public function applyLateFee(
        ApplyLateFeeRequest $request,
        Invoice $invoice,
        PaymentTermsAdjustmentService $terms
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        try {
            $updated = $terms->applyLateFeeToInvoice(
                $invoice,
                $request->user(),
                $request->validated('reason'),
                $request->ip()
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'invoice' => $updated->load(['customer', 'template', 'items', 'payments', 'chaserLogs']),
        ]);
    }

    public function updateDraftPaymentTerms(
        UpdateDraftPaymentTermsRequest $request,
        Invoice $invoice,
        PaymentTermsAdjustmentService $terms,
        AuditLogger $audit
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        try {
            $terms->guardDraftTermModification($invoice);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        try {
            $resolved = $terms->resolveInvoiceTerms($business, $request->validated() + [
                'issue_date' => $invoice->issue_date?->toDateString(),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $invoice->update($resolved);
        $audit->log($business, $request->user(), 'invoice.payment_terms_updated', $invoice, $resolved, $request->ip());

        return response()->json([
            'invoice' => $invoice->fresh(['customer', 'template', 'items', 'payments', 'chaserLogs']),
        ]);
    }

    public function updatePaymentTermsSettings(
        UpdatePaymentTermsSettingsRequest $request,
        PaymentTermsAdjustmentService $terms
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'settings.manage');

        try {
            $updated = $terms->updateOrganizationDefaultTerms($business, $request->validated(), $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'business' => $updated,
        ]);
    }

    public function makeRecurring(
        Request $request,
        Invoice $invoice,
        CreateRecurringInvoiceAction $action,
        RecurringInvoiceQueryService $recurringQuery,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.create');

        if ($denied = $recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        abort_if(
            $invoice->document_type !== Invoice::DOC_INVOICE,
            422,
            'Only formal invoices can be converted into recurring schedules.'
        );

        abort_if(
            $invoice->status === Invoice::STATUS_VOID,
            422,
            'Void invoices cannot be made recurring.'
        );

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'frequency' => ['required', 'in:weekly,monthly,quarterly,yearly,custom'],
            'custom_interval_days' => ['nullable', 'required_if:frequency,custom', 'integer', 'min:1', 'max:365'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'due_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'auto_send_email' => ['nullable', 'boolean'],
            'send_reminders' => ['nullable', 'boolean'],
        ]);

        $invoice->loadMissing(['customer', 'items']);

        $items = $invoice->items->map(fn ($item) => [
            'catalog_item_id' => $item->catalog_item_id,
            'description' => $item->description,
            'quantity' => (float) $item->quantity,
            'unit_price_kobo' => (int) $item->unit_price_kobo,
            'tax_treatment' => $item->tax_treatment ?? Invoice::TAX_TAXABLE,
            'hsn_sac_code' => $item->hsn_sac_code,
            'discount_kobo' => (int) ($item->discount_kobo ?? 0),
        ])->values()->all();

        abort_if($items === [], 422, 'Invoice must have at least one line item to become recurring.');

        $defaultDueDays = ($invoice->issue_date && $invoice->due_date)
            ? max(1, (int) $invoice->issue_date->diffInDays($invoice->due_date))
            : 14;

        $customerLabel = $invoice->customer?->company_name ?: $invoice->customer?->name ?: $invoice->invoice_number;
        $title = trim((string) ($validated['title'] ?? '')) ?: "{$customerLabel} — Recurring ({$invoice->invoice_number})";

        $schedule = $action->execute($business, $invoice->customer, $request->user(), [
            'title' => mb_substr($title, 0, 160),
            'template_id' => $invoice->template_id,
            'frequency' => $validated['frequency'],
            'custom_interval_days' => $validated['custom_interval_days'] ?? null,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
            'due_days' => $validated['due_days'] ?? $defaultDueDays,
            'auto_send_email' => $validated['auto_send_email'] ?? true,
            'send_reminders' => $validated['send_reminders'] ?? true,
            'vat_rate' => $invoice->vat_rate,
            'wht_rate' => $invoice->wht_rate,
            'wht_category' => $invoice->wht_category,
            'discount_type' => $invoice->discount_type ?? 'none',
            'discount_value' => $invoice->discount_value ?? 0,
            'discount_fixed_kobo' => $invoice->discount_kobo ?? 0,
            'early_discount_enabled' => $invoice->early_discount_enabled ?? false,
            'early_discount_rate' => $invoice->early_discount_rate ?? 0,
            'early_discount_days' => $invoice->early_discount_days ?? 0,
            'late_fee_enabled' => $invoice->late_fee_enabled ?? false,
            'late_fee_type' => $invoice->late_fee_type ?? 'percent',
            'late_fee_value' => $invoice->late_fee_value ?? 0,
            'late_fee_fixed_kobo' => $invoice->late_fee_fixed_kobo ?? 0,
            'late_fee_grace_days' => $invoice->late_fee_grace_days ?? 0,
            'late_fee_max_kobo' => $invoice->late_fee_max_kobo,
            'notes' => $invoice->notes,
            'payment_instructions' => $invoice->payment_instructions,
            'items' => $items,
        ], $request->ip());

        return response()->json([
            'recurring_invoice' => $schedule,
        ], 201);
    }

    public function bulkDestroyDrafts(
        BulkDeleteDraftDocumentsRequest $request,
        BulkDeleteDraftDocumentsAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.delete');

        $result = $action->execute(
            $business,
            $request->user(),
            $request->validated('ids'),
            false,
            $request->ip(),
        );

        $msg = "Deleted {$result['deleted_count']} draft invoice(s).";
        if ($result['skipped_count'] > 0) {
            $msg .= " Skipped {$result['skipped_count']} non-draft or paid invoice(s).";
        }

        return response()->json([
            'message' => $msg,
            ...$result,
        ]);
    }
}
