<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Invoicing\Actions\BulkDeleteDraftDocumentsAction;
use Modules\Invoicing\Actions\CreateInvoiceAction;
use Modules\Invoicing\Actions\EmailInvoiceAction;
use Modules\Invoicing\Actions\ImportInvoicesAction;
use Modules\Invoicing\Actions\IssueCreditNoteAction;
use Modules\Invoicing\Actions\MakeInvoiceRecurringAction;
use Modules\Invoicing\Actions\RecordWhtCreditNoteAction;
use Modules\Invoicing\Actions\ScheduleInvoiceAction;
use Modules\Invoicing\Actions\SyncInvoiceMilestonesAction;
use Modules\Invoicing\Actions\UpdateDraftPaymentTermsAction;
use Modules\Invoicing\Http\Requests\IssueCreditNoteRequest;
use Modules\Invoicing\Http\Requests\SyncMilestonesRequest;
use Modules\Invoicing\Services\InvoiceMistakeGuardService;
use Modules\Invoicing\Actions\RegenerateInvoiceLinkAction;
use Modules\Invoicing\Actions\SendInvoiceAction;
use Modules\Invoicing\Actions\SendInvoiceWhatsappLinkAction;
use Modules\Invoicing\Actions\SetInvoiceTemplateAction;
use Modules\Invoicing\Actions\UpdateInvoiceAction;
use Modules\Invoicing\Actions\UpdateInvoiceChaserPauseAction;
use Modules\Invoicing\Actions\UpdateInvoiceDisputeAction;
use Modules\Invoicing\Actions\VoidInvoiceAction;
use Modules\Invoicing\Data\DocumentImportData;
use Modules\Invoicing\Data\ExportInvoicesData;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Invoicing\Http\Requests\ApplyLateFeeRequest;
use Modules\Invoicing\Http\Requests\BulkDeleteDraftDocumentsRequest;
use Modules\Invoicing\Http\Requests\CreditApproveInvoiceRequest;
use Modules\Invoicing\Http\Requests\CreditRejectInvoiceRequest;
use Modules\Invoicing\Http\Requests\DisputeInvoiceRequest;
use Modules\Invoicing\Http\Requests\EmailInvoiceRequest;
use Modules\Invoicing\Http\Requests\ExportInvoicesRequest;
use Modules\Invoicing\Http\Requests\ImportDocumentFileRequest;
use Modules\Invoicing\Http\Requests\InspectDocumentImportRequest;
use Modules\Invoicing\Http\Requests\MakeInvoiceRecurringRequest;
use Modules\Invoicing\Http\Requests\RecordWhtCreditNoteRequest;
use Modules\Invoicing\Http\Requests\ScheduleInvoiceRequest;
use Modules\Invoicing\Http\Requests\SendInvoiceRequest;
use Modules\Invoicing\Http\Requests\SetChaserPauseRequest;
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

    public function setChaserPause(
        SetChaserPauseRequest $request,
        Invoice $invoice,
        UpdateInvoiceChaserPauseAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        return response()->json([
            'invoice' => $action->execute($invoice, (bool) $request->validated('chaser_paused')),
        ]);
    }

    public function setSchedule(ScheduleInvoiceRequest $request, Invoice $invoice, ScheduleInvoiceAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.send', 'invoices.edit']);

        try {
            $updated = $action->execute(
                $business,
                $invoice,
                $request->user(),
                $request->validated('scheduled_send_at'),
                $request->ip(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['invoice' => $updated]);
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
        ExportInvoicesRequest $request,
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

        return $exportService->export(
            $business,
            $request->user(),
            ExportInvoicesData::fromRequest($request)->toArray(),
            $request->ip(),
        );
    }

    public function inspectImport(InspectDocumentImportRequest $request, ImportInvoicesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');
        $data = DocumentImportData::fromInspectRequest($request);

        return response()->json($action->inspect($data->file, $data->encoding, $data->sheet));
    }

    public function import(ImportDocumentFileRequest $request, ImportInvoicesAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'invoices.create');
        $data = DocumentImportData::fromImportRequest($request);

        $result = $action->execute(
            $business,
            $request->user(),
            $data->file,
            $data->ipAddress,
            $data->encoding,
            $data->fieldMap,
            $data->sheet,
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
            'invoice' => $updated->load(['customer', 'template', 'items', 'milestones', 'creditNotes', 'payments', 'chaserLogs']),
        ]);
    }

    public function updateDraftPaymentTerms(
        UpdateDraftPaymentTermsRequest $request,
        Invoice $invoice,
        UpdateDraftPaymentTermsAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        try {
            $updated = $action->execute($business, $invoice, $request->user(), $request->validated(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['invoice' => $updated]);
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
        MakeInvoiceRecurringRequest $request,
        Invoice $invoice,
        MakeInvoiceRecurringAction $action,
        RecurringInvoiceQueryService $recurringQuery,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.create');

        if ($denied = $recurringQuery->ensureEntitled($business)) {
            return $denied;
        }

        try {
            $schedule = $action->execute($business, $invoice, $request->user(), $request->validated(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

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

    public function syncMilestones(
        SyncMilestonesRequest $request,
        Invoice $invoice,
        SyncInvoiceMilestonesAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        if (in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)) {
            return response()->json(['message' => 'Cannot edit milestones on a paid or voided invoice.'], 422);
        }

        try {
            $milestones = $action->execute($invoice, $request->validated('milestones'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'milestones' => $milestones,
            'invoice' => $invoice->fresh('milestones'),
        ]);
    }

    public function issueCreditNote(
        IssueCreditNoteRequest $request,
        Invoice $invoice,
        IssueCreditNoteAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.edit');

        try {
            $creditNote = $action->execute(
                $business,
                $invoice,
                $request->user(),
                $request->validated(),
                $request->ip(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'credit_note' => $creditNote,
            'invoice' => $invoice->fresh(['creditNotes', 'milestones']),
        ], 201);
    }

    public function guardCheck(
        Request $request,
        Invoice $invoice,
        InvoiceMistakeGuardService $mistakeGuard,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'invoices.view');

        return response()->json($mistakeGuard->inspect($business, $invoice));
    }
}
