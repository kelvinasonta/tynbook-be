<?php

namespace Modules\Payments\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Payments\Actions\ProcessGatewayWebhookAction;
use Modules\Payments\Services\FlutterwaveService;
use RuntimeException;

class VerifyFlutterwaveWebhookJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    public int $uniqueFor = 300;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $event,
        public readonly string $reference,
        public readonly array $data,
        public readonly array $meta,
        public readonly ?string $tenantSecretKey,
        public readonly bool $platformVerified,
    ) {}

    public function uniqueId(): string
    {
        return 'flw_webhook:'.$this->reference;
    }

    public function handle(
        FlutterwaveService $flutterwave,
        ProcessGatewayWebhookAction $processWebhook,
    ): void {
        try {
            $verified = $flutterwave->verifyTransaction($this->reference, null, $this->tenantSecretKey);
        } catch (RuntimeException $e) {
            Log::warning('Flutterwave webhook verification retry scheduled', [
                'reference' => $this->reference,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        if (($verified['status'] ?? null) !== 'success') {
            return;
        }

        $currency = strtoupper((string) ($verified['currency'] ?? ''));
        if ($currency === '') {
            return;
        }

        $claimedAmountKobo = (int) round(((float) ($this->data['amount'] ?? 0)) * 100);
        $amountKobo = (int) ($verified['amount_kobo'] ?? 0);
        if ($amountKobo <= 0 || ($claimedAmountKobo > 0 && $claimedAmountKobo !== $amountKobo)) {
            return;
        }

        $verifiedData = is_array($verified['raw'] ?? null) ? array_merge($this->data, $verified['raw']) : $this->data;
        $matchedInvoice = $processWebhook->resolveInvoiceFromMetadata($this->meta);

        $processWebhook->execute(
            provider: 'flutterwave',
            event: $this->event,
            reference: $this->reference,
            amountKobo: $amountKobo,
            data: $verifiedData,
            metadata: $this->meta,
            payerName: (string) ($verifiedData['customer']['email'] ?? $this->data['customer']['email'] ?? 'Flutterwave Checkout'),
            matchedInvoice: $matchedInvoice,
            allowSubscription: $this->platformVerified,
            currency: $currency,
        );
    }
}
