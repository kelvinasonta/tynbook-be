<?php

namespace Modules\Payments\Http\Controllers;

use Modules\Payments\Actions\RecordPaymentAction;
use Modules\Payments\Actions\VerifyPaymentAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Payments\Http\Requests\StorePaymentRequest;
use Modules\Payments\Http\Requests\VerifyPaymentRequest;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

class PaymentController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly PaymentService $paymentService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $status = $request->query('status');
        $this->authorizeAnyPermission(
            $request,
            $business,
            $status === 'confirmed' ? ['receipts.view', 'payments.view'] : ['payments.view']
        );

        $paginator = $this->paymentService->paginateForBusiness(
            $business,
            is_string($status) ? $status : null,
            (string) $request->query('search', ''),
            $this->perPage($request),
        );

        return response()->json([
            'payments' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
            'summary' => $this->paymentService->summaryForBusiness($business),
        ]);
    }

    public function store(StorePaymentRequest $request, Invoice $invoice, RecordPaymentAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invoice->business_id, $business);
        $this->authorizePermission($request, $business, 'payments.create');

        $result = $action->execute(
            $business,
            $invoice,
            $request->user(),
            $request->validated(),
            $request->input('frontend_url'),
            $request->ip(),
        );

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json($result, 201);
    }

    public function verify(VerifyPaymentRequest $request, Payment $payment, VerifyPaymentAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($payment->business_id, $business);
        $this->authorizePermission($request, $business, 'payments.approve');

        if ($payment->status !== Payment::STATUS_PENDING) {
            return response()->json(['message' => 'Payment has already been processed.'], 422);
        }

        try {
            $result = $action->execute(
                $business,
                $payment,
                $request->user(),
                (bool) $request->validated('approve'),
                $request->input('frontend_url'),
                $request->ip(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function receiptPdf(Request $request, Payment $payment): Response
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($payment->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['receipts.view', 'receipts.export', 'payments.view']);

        if ($payment->status !== Payment::STATUS_CONFIRMED) {
            abort(422, 'Receipts can only be generated for verified, confirmed payments.');
        }

        $template = null;
        if ($request->filled('template_id')) {
            $template = DocumentTemplate::findOrFail($request->integer('template_id'));
            $this->assertBelongsToBusiness($template->business_id, $business);
        }

        $pdf = $this->paymentService->generateReceiptPdf($payment, $template);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$pdf['filename']}\"",
        ]);
    }
}
