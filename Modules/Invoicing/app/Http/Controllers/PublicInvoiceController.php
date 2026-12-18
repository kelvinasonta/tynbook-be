<?php

namespace Modules\Invoicing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Modules\Invoicing\Data\PublicCheckoutData;
use Modules\Invoicing\Http\Requests\PublicInvoiceCheckoutRequest;
use Modules\Invoicing\Services\PublicInvoiceService;
use Modules\Payments\Http\Requests\SubmitTransferProofRequest;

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

    public function submitTransferProof(SubmitTransferProofRequest $request, string $token): JsonResponse
    {
        return $this->publicInvoices->submitTransferProof($token, $request->validated());
    }

    public function initializeCheckout(PublicInvoiceCheckoutRequest $request, string $token): JsonResponse
    {
        return $this->publicInvoices->initializeCheckout(
            $token,
            PublicCheckoutData::fromRequest($request->validated()),
        );
    }
}
