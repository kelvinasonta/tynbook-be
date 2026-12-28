<?php

namespace Modules\Payments\Services;

use Illuminate\Support\Facades\Http;
use Modules\Payments\Contracts\PaymentGatewayInterface;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use RuntimeException;
use Throwable;

class FlutterwaveService implements PaymentGatewayInterface
{
    public function key(): string
    {
        return 'flutterwave';
    }

    public function label(): string
    {
        return 'Flutterwave';
    }

    public function isConfigured(?string $secretKey = null): bool
    {
        return trim((string) ($secretKey ?? config('services.flutterwave.secret_key'))) !== '';
    }

    public function baseUrl(): string
    {
        return rtrim((string) config('services.flutterwave.base_url', 'https://api.flutterwave.com/v3'), '/');
    }

    public function planIdFor(?string $planId): ?string
    {
        $id = match ($planId) {
            'growth' => config('services.flutterwave.growth_plan_id') ?: config('services.flutterwave.business_plan_id'),
            'business' => config('services.flutterwave.business_plan_id') ?: config('services.flutterwave.growth_plan_id'),
            'enterprise' => config('services.flutterwave.enterprise_plan_id'),
            default => null,
        };

        $trimmed = trim((string) $id);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function initializeCheckout(array $params): array
    {
        $secret = trim((string) ($params['secret_key'] ?? config('services.flutterwave.secret_key')));
        if ($secret === '') {
            throw new RuntimeException('Flutterwave secret key is not configured.');
        }

        $currency = strtoupper((string) ($params['currency'] ?? 'NGN'));
        $amountMajor = round(((int) $params['amount_kobo']) / 100, 2);
        $reference = (string) $params['reference'];
        $callbackUrl = (string) $params['callback_url'];
        $separator = str_contains($callbackUrl, '?') ? '&' : '?';
        $redirectUrl = $callbackUrl.$separator.'reference='.urlencode($reference).'&provider=flutterwave';

        $brandName = PlatformBrand::name();
        $payload = [
            'tx_ref' => $reference,
            'amount' => $amountMajor,
            'currency' => $currency,
            'redirect_url' => $redirectUrl,
            'customer' => [
                'email' => (string) $params['email'],
                'name' => (string) ($params['customer_name'] ?? "{$brandName} Customer"),
            ],
            'customizations' => [
                'title' => (string) ($params['brand_title'] ?? "{$brandName} Billing"),
                'description' => (string) ($params['description'] ?? "{$brandName} Subscription & Invoice Payment"),
            ],
            'meta' => array_merge($params['metadata'] ?? [], [
                'reference' => $reference,
            ]),
        ];

        $planId = ($params['billing_cycle'] ?? 'monthly') === 'monthly'
            ? $this->planIdFor($params['plan'] ?? null)
            : null;
        if ($planId !== null && empty($params['secret_key'])) {
            $payload['payment_plan'] = $planId;
        }

        $secrets = [$secret, (string) config('services.flutterwave.secret_key')];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(20)
                ->post($this->baseUrl().'/payments', $payload);
        } catch (Throwable $e) {
            throw new RuntimeException(
                SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
                0,
                $e
            );
        }

        if ($response->failed() || strtolower((string) $response->json('status')) !== 'success') {
            $msg = SecurityHelpers::redactSecrets(
                (string) ($response->json('message') ?? 'Flutterwave payment initialization failed.'),
                $secrets
            );
            throw new RuntimeException($msg);
        }

        $link = (string) ($response->json('data.link') ?? '');
        if ($link === '') {
            throw new RuntimeException('Flutterwave did not return a payment link.');
        }

        return [
            'authorization_url' => $link,
            'provider_reference' => $reference,
            'raw' => (array) ($response->json('data') ?? []),
        ];
    }

    public function verifyTransaction(string $reference, ?string $providerReference = null, ?string $secretKey = null): array
    {
        $secret = trim((string) ($secretKey ?? config('services.flutterwave.secret_key')));
        if ($secret === '') {
            throw new RuntimeException('Flutterwave secret key is not configured.');
        }

        $secrets = [$secret, (string) config('services.flutterwave.secret_key')];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(20)
                ->get($this->baseUrl().'/transactions/verify_by_reference', [
                    'tx_ref' => $reference,
                ]);
        } catch (Throwable $e) {
            throw new RuntimeException(
                SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
                0,
                $e
            );
        }

        if ($response->failed() || strtolower((string) $response->json('status')) !== 'success') {
            $msg = SecurityHelpers::redactSecrets(
                (string) ($response->json('message') ?? 'Unable to verify Flutterwave transaction.'),
                $secrets
            );
            throw new RuntimeException($msg);
        }

        $data = (array) ($response->json('data') ?? []);
        $rawStatus = strtolower((string) ($data['status'] ?? 'pending'));
        $normalizedStatus = match ($rawStatus) {
            'successful', 'success', 'completed' => 'success',
            'failed', 'cancelled', 'canceled', 'abandoned' => 'failed',
            default => 'pending',
        };

        // Flutterwave returns amount in major units (NGN) -> convert to integer kobo
        $amountMajor = (float) ($data['amount'] ?? 0);
        $amountKobo = (int) round($amountMajor * 100);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));

        return [
            'status' => $normalizedStatus,
            'amount_kobo' => $amountKobo,
            'currency' => $currency,
            'gateway_response' => (string) ($data['processor_response'] ?? $rawStatus),
            'customer_code' => isset($data['customer']['id']) ? (string) $data['customer']['id'] : null,
            'subscription_code' => isset($data['plan']) ? (string) $data['plan'] : null,
            'raw' => $data,
        ];
    }

    public function verifyWebhookHash(string $verifHashHeader, ?string $configuredHash = null): bool
    {
        $expected = trim((string) ($configuredHash ?? config('services.flutterwave.webhook_hash')));
        $provided = trim($verifHashHeader);

        if ($expected === '' || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }
}
