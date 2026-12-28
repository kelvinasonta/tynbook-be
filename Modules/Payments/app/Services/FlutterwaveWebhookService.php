<?php

namespace Modules\Payments\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payments\Actions\ProcessGatewayWebhookAction;
use Modules\Payments\Jobs\VerifyFlutterwaveWebhookJob;

class FlutterwaveWebhookService
{
    public function __construct(
        private readonly FlutterwaveService $flutterwave,
        private readonly ProcessGatewayWebhookAction $processWebhook,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $verifHash = (string) $request->header('verif-hash', '');
        $payload = $request->json()->all();
        $event = strtolower((string) ($payload['event'] ?? ''));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $meta = is_array($payload['meta_data'] ?? $data['meta'] ?? null)
            ? (array) ($payload['meta_data'] ?? $data['meta'])
            : [];

        $platformVerified = $this->flutterwave->verifyWebhookHash($verifHash);
        $tenantSecretKey = null;

        if (! $platformVerified) {
            $matchedInvoice = $this->processWebhook->resolveInvoiceFromMetadata($meta);
            $tenantHash = trim((string) ($matchedInvoice?->business?->flutterwave_webhook_secret ?? ''));
            $tenantSecretKey = trim((string) ($matchedInvoice?->business?->flutterwave_secret_key ?? '')) ?: null;

            if ($tenantHash === '' || ! $this->flutterwave->verifyWebhookHash($verifHash, $tenantHash)) {
                return response()->json(['message' => 'Invalid Flutterwave webhook signature.'], 401);
            }
        }

        $txStatus = strtolower((string) ($data['status'] ?? ''));

        if ($event !== 'charge.completed' || $txStatus !== 'successful') {
            return response()->json(['status' => 'ignored', 'event' => $event]);
        }

        $reference = trim((string) ($data['tx_ref'] ?? ''));
        if ($reference === '') {
            return response()->json(['status' => 'ignored', 'reason' => 'missing_reference']);
        }

        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        if ($currency === '') {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        VerifyFlutterwaveWebhookJob::dispatch(
            event: $event,
            reference: $reference,
            data: $data,
            meta: $meta,
            tenantSecretKey: $tenantSecretKey,
            platformVerified: $platformVerified,
        );

        return response()->json(['status' => 'queued']);
    }
}
