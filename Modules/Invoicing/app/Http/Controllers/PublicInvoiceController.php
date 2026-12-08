<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Payments\Actions\SubmitTransferProofAction;
use App\Http\Controllers\Controller;
use Modules\Payments\Http\Requests\SubmitTransferProofRequest;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\PublicInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use InvalidArgumentException;

class PublicInvoiceController extends Controller
{
    public function __construct(
        private readonly PublicInvoiceService $publicInvoices,
    ) {}

    public function show(string $token): JsonResponse
    {
        return response()->json(
            $this->publicInvoices->getPublicInvoicePayload($token)
        );
    }

    public function showReceipt(string $token): JsonResponse
    {
        return response()->json([
            'receipt' => $this->publicInvoices->getPublicReceipt($token),
        ]);
    }

    public function receiptPdf(string $token): Response
    {
        $pdf = $this->publicInvoices->generatePublicReceiptPdf($token);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$pdf['filename']}\"",
        ]);
    }

    public function submitTransferProof(
        SubmitTransferProofRequest $request,
        string $token,
        SubmitTransferProofAction $action
    ): JsonResponse {
        $invoice = Invoice::where('public_token', $token)->firstOrFail();

        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            return response()->json([
                'message' => 'Convert this quotation or proforma to a formal invoice before submitting transfer proof.',
            ], 422);
        }

        if ($invoice->credit_approval_status === Invoice::CREDIT_PENDING) {
            return response()->json([
                'message' => 'This invoice is awaiting owner credit-limit approval and cannot accept transfer proof yet.',
            ], 422);
        }

        if (
            in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)
            || $invoice->credit_approval_status === Invoice::CREDIT_REJECTED
        ) {
            return response()->json(['message' => 'This invoice is already settled or voided.'], 422);
        }

        try {
            $payment = $action->execute($invoice, $request->validated());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'payment' => $payment,
            'message' => 'Transfer proof submitted! The business finance desk will confirm shortly.',
        ], 201);
    }
}
