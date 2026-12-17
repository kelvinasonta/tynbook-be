<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payments\Actions\ProcessGatewayWebhookAction;
use Modules\Payments\Services\BachsService;

class BachsWebhookController extends Controller
{
    public function __construct(
        private readonly BachsService $bachs,
        private readonly ProcessGatewayWebhookAction $processWebhook,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $signature = (string) $request->header('X-Bachs-Signature', '');
        $payload = $request->json()->all();
        $event = strtolower((string) ($payload['event'] ?? $payload['type'] ?? ''));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        // Verify signature against platform secret or tenant BYO Bachs secret
        $platformVerified = $this->bachs->verifyWebhookSignature($rawBody, $signature);
        $matchedInvoice = null;

        if (! $platformVerified) {
            $matchedInvoice = $this->processWebhook->resolveInvoiceFromMetadata($metadata);
            $tenantSecret = trim((string) (
                $matchedInvoice?->business?->bachs_webhook_secret
                ?: $matchedInvoice?->business?->bachs_secret_key
                ?: ''
            ));
            if ($tenantSecret === '' || ! $this->bachs->verifyWebhookSignature($rawBody, $signature, $tenantSecret)) {
                return response()->json(['message' => 'Invalid Bachs webhook signature.'], 401);
            }
        }

        if (! in_array($event, ['collection.succeeded', 'checkout.session.completed', 'payment.succeeded'], true)) {
            return response()->json(['status' => 'ignored', 'event' => $event]);
        }

        $reference = trim((string) ($data['reference'] ?? $metadata['reference'] ?? ''));
        if ($reference === '') {
            return response()->json(['status' => 'ignored', 'reason' => 'missing_reference']);
        }

        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        if ($currency !== 'NGN') {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        $amountKobo = (int) ($data['amount'] ?? $data['amount_total'] ?? 0);

        return $this->processWebhook->execute(
            provider: 'bachs',
            event: $event,
            reference: $reference,
            amountKobo: $amountKobo,
            data: $data,
            metadata: $metadata,
            payerName: (string) ($data['customer_email'] ?? 'Bachs Checkout'),
            matchedInvoice: $matchedInvoice,
            allowSubscription: $platformVerified,
        );
    }
}
