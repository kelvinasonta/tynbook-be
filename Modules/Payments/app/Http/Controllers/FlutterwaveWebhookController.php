<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payments\Actions\ProcessGatewayWebhookAction;
use Modules\Payments\Services\FlutterwaveService;
use RuntimeException;

class FlutterwaveWebhookController extends Controller
{
    public function __construct(
        private readonly FlutterwaveService $flutterwave,
        private readonly ProcessGatewayWebhookAction $processWebhook,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $verifHash = (string) $request->header('verif-hash', '');
        if (! $this->flutterwave->verifyWebhookHash($verifHash)) {
            return response()->json(['message' => 'Invalid Flutterwave webhook signature.'], 401);
        }

        $payload = $request->json()->all();
        $event = strtolower((string) ($payload['event'] ?? ''));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $txStatus = strtolower((string) ($data['status'] ?? ''));

        if ($event !== 'charge.completed' || $txStatus !== 'successful') {
            return response()->json(['status' => 'ignored', 'event' => $event]);
        }

        $reference = trim((string) ($data['tx_ref'] ?? ''));
        if ($reference === '') {
            return response()->json(['status' => 'ignored', 'reason' => 'missing_reference']);
        }

        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        if ($currency !== 'NGN') {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        // Verify server-to-server because Flutterwave's verif-hash header is a static shared secret.
        try {
            $verified = $this->flutterwave->verifyTransaction($reference);
        } catch (RuntimeException) {
            return response()->json(['message' => 'Unable to verify Flutterwave transaction.'], 502);
        }

        if (($verified['status'] ?? null) !== 'success') {
            return response()->json(['message' => 'Transaction has not succeeded on Flutterwave.'], 422);
        }

        if (strtoupper((string) ($verified['currency'] ?? '')) !== 'NGN') {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        $claimedAmountKobo = (int) round(((float) ($data['amount'] ?? 0)) * 100);
        $amountKobo = (int) ($verified['amount_kobo'] ?? 0);
        if ($amountKobo <= 0 || ($claimedAmountKobo > 0 && $claimedAmountKobo !== $amountKobo)) {
            return response()->json(['message' => 'Webhook amount mismatch or invalid amount.'], 422);
        }

        $verifiedData = is_array($verified['raw'] ?? null) ? array_merge($data, $verified['raw']) : $data;
        $meta = is_array($payload['meta_data'] ?? $data['meta'] ?? null)
            ? (array) ($payload['meta_data'] ?? $data['meta'])
            : [];

        return $this->processWebhook->execute(
            provider: 'flutterwave',
            event: $event,
            reference: $reference,
            amountKobo: $amountKobo,
            data: $verifiedData,
            metadata: $meta,
            payerName: (string) ($verifiedData['customer']['email'] ?? $data['customer']['email'] ?? 'Flutterwave Checkout'),
        );
    }
}
