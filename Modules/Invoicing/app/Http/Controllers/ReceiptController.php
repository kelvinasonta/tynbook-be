<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Invoicing\Http\Requests\SendReceiptRequest;
use Modules\Invoicing\Http\Requests\SetReceiptTemplateRequest;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Payments\Services\ReceiptService;
use Modules\Invoicing\Services\ReceiptInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

class ReceiptController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ReceiptInboxService $inboxService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'receipts.view');

        $paginator = $this->inboxService->paginateForBusiness(
            $business,
            is_string($request->query('invoice_id')) ? $request->query('invoice_id') : null,
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'receipts' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function show(Request $request, Receipt $receipt): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($receipt->business_id, $business);
        $this->authorizePermission($request, $business, 'receipts.view');

        return response()->json([
            'receipt' => $this->inboxService->loadDetail($receipt),
        ]);
    }

    public function setTemplate(SetReceiptTemplateRequest $request, Receipt $receipt): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($receipt->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['receipts.export', 'templates.view', 'payments.approve']);

        $templateId = $request->validated('template_id');
        if (! empty($templateId)) {
            $tpl = DocumentTemplate::findOrFail($templateId);
            $this->assertBelongsToBusiness($tpl->business_id, $business);
        }

        return response()->json([
            'receipt' => $this->inboxService->setTemplate($receipt, $templateId),
        ]);
    }

    public function pdf(Request $request, Receipt $receipt): Response
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($receipt->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['receipts.view', 'receipts.export', 'payments.view']);

        $receipt->loadMissing('payment');
        if (! $receipt->payment || $receipt->payment->status !== Payment::STATUS_CONFIRMED) {
            abort(422, 'Receipts can only be generated for verified, confirmed payments.');
        }

        $template = null;
        if ($request->filled('template_id')) {
            $template = DocumentTemplate::findOrFail($request->integer('template_id'));
            $this->assertBelongsToBusiness($template->business_id, $business);
        }

        $pdf = $this->inboxService->generatePdf($receipt, $template);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$pdf['filename']}\"",
        ]);
    }

    public function send(SendReceiptRequest $request, Receipt $receipt, ReceiptService $receipts): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($receipt->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['receipts.view', 'receipts.export', 'payments.view', 'invoices.send']);

        $validated = $request->validated();

        try {
            $result = $receipts->dispatchConfirmations(
                $receipt,
                $validated['channels'] ?? ['email'],
                $validated['recipient_email'] ?? null,
                $validated['message'] ?? null,
                $validated['frontend_url'] ?? null,
                $request->user(),
                $request->ip()
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function regenerateLink(Request $request, Receipt $receipt, ReceiptService $receipts): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($receipt->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['receipts.export', 'payments.approve', 'settings.edit']);

        $updated = $receipts->regenerateShareLink($receipt, $request->user(), $request->ip());

        return response()->json(['receipt' => $updated]);
    }
}
