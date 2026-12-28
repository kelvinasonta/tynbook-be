<?php

namespace Modules\Invoicing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Modules\Invoicing\Actions\RecordInvoiceViewAction;
use Modules\Invoicing\Data\AcceptQuoteSignatureData;
use Modules\Invoicing\Data\PublicCheckoutData;
use Modules\Invoicing\Data\SubmitQuoteCounterOfferData;
use Modules\Invoicing\Data\UpdateQuoteOptionsData;
use Modules\Invoicing\Http\Requests\AcceptQuoteSignatureRequest;
use Modules\Invoicing\Http\Requests\PublicInvoiceCheckoutRequest;
use Modules\Invoicing\Http\Requests\SubmitQuoteCounterOfferRequest;
use Modules\Invoicing\Http\Requests\UpdateQuoteOptionsRequest;
use Modules\Invoicing\Services\InteractiveQuoteService;
use Modules\Invoicing\Services\PublicInvoiceService;
use Modules\Payments\Http\Requests\SubmitTransferProofRequest;

class PublicInvoiceController extends Controller
{
    public function __construct(
        private readonly PublicInvoiceService $publicInvoices,
    ) {}

    public function show(Request $request, string $token, RecordInvoiceViewAction $recordView): JsonResponse
    {
        $payload = $this->publicInvoices->getPublicInvoicePayload($token);
        $invoice = $payload['invoice'] ?? null;
        if ($invoice && ! in_array($invoice->status, ['draft', 'void'], true)) {
            $recordView->execute($invoice, $request->ip(), $request->userAgent());
        }

        return response()->json($payload);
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

    public function updateQuoteOptions(
        UpdateQuoteOptionsRequest $request,
        string $token,
        InteractiveQuoteService $interactive,
    ): JsonResponse {
        $data = UpdateQuoteOptionsData::fromRequest($request);

        try {
            return response()->json($interactive->updateSelectedOptions($token, $data->selectedItemIds));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function acceptQuoteWithSignature(
        AcceptQuoteSignatureRequest $request,
        string $token,
        InteractiveQuoteService $interactive,
    ): JsonResponse {
        $data = AcceptQuoteSignatureData::fromRequest($request);

        try {
            return response()->json($interactive->acceptWithSignature($token, $data->toArray(), $data->ipAddress));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function submitQuoteCounterOffer(
        SubmitQuoteCounterOfferRequest $request,
        string $token,
        InteractiveQuoteService $interactive,
    ): JsonResponse {
        $data = SubmitQuoteCounterOfferData::fromRequest($request);

        try {
            return response()->json($interactive->submitCounterOffer($token, $data->notes, $data->ipAddress));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
