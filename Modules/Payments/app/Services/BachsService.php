<?php

namespace Modules\Payments\Services;

use Illuminate\Support\Facades\Http;
use Modules\Payments\Contracts\PaymentGatewayInterface;
use Modules\Shared\Support\SecurityHelpers;
use RuntimeException;
use Throwable;

class BachsService implements PaymentGatewayInterface
{
    private const WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS = 300;
    public function key(): string
    {
        return 'bachs';
    }

    public function label(): string
    {
        return 'Bachs';
    }

    public function isConfigured(?string $secretKey = null): bool
    {
        return trim((string) ($secretKey ?? config('services.bachs.secret_key'))) !== '';
    }

    public function baseUrl(?string $secretKey = null): string
    {
        $configured = trim((string) config('services.bachs.base_url', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $key = trim((string) ($secretKey ?? config('services.bachs.secret_key', '')));

        return str_starts_with($key, 'sk_sandbox_')
            ? 'https://sandbox-api.bachs.io'
            : 'https://api.bachs.io';
    }

    public function productIdFor(?string $planId): ?string
    {
        $id = match ($planId) {
            'growth' => config('services.bachs.growth_product_id') ?: config('services.bachs.business_product_id'),
            'business' => config('services.bachs.business_product_id') ?: config('services.bachs.growth_product_id'),
            'enterprise' => config('services.bachs.enterprise_product_id'),
            default => null,
        };

        $trimmed = trim((string) $id);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function initializeCheckout(array $params): array
    {
        $secret = trim((string) ($params['secret_key'] ?? config('services.bachs.secret_key')));
        if ($secret === '') {
            throw new RuntimeException('Bachs secret key is not configured.');
        }

        $currency = strtoupper((string) ($params['currency'] ?? 'NGN'));
        $amountKobo = (int) $params['amount_kobo'];
        $reference = (string) $params['reference'];
        $callbackUrl = (string) $params['callback_url'];
        $cancelUrl = (string) ($params['cancel_url'] ?? $callbackUrl);
        $productId = $this->productIdFor($params['plan'] ?? null);

        $separator = str_contains($callbackUrl, '?') ? '&' : '?';
        $successUrl = $callbackUrl.$separator.'reference='.urlencode($reference).'&provider=bachs';

        $payload = [
            'reference' => $reference,
            'customer_email' => (string) $params['email'],
            'currency' => $currency,
            'amount' => $amountKobo,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => array_merge($params['metadata'] ?? [], [
                'reference' => $reference,
            ]),
        ];

        if ($productId !== null) {
            $payload['product_cart'] = [
                ['product_id' => $productId, 'quantity' => 1],
            ];
        }

        $secrets = [$secret, (string) config('services.bachs.secret_key')];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(20)
                ->post($this->baseUrl($secret).'/v1/checkout-sessions', $payload);
        } catch (Throwable $e) {
            throw new RuntimeException(
                SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
                0,
                $e
            );
        }

        if ($response->failed()) {
            $msg = SecurityHelpers::redactSecrets(
                (string) ($response->json('message') ?? $response->json('error.message') ?? 'Bachs checkout initialization failed.'),
                $secrets
            );
            throw new RuntimeException($msg);
        }

        $body = $response->json('data') ?? $response->json();
        $checkoutUrl = (string) ($body['checkout_url'] ?? $body['url'] ?? '');
        if ($checkoutUrl === '') {
            throw new RuntimeException('Bachs did not return a checkout URL.');
        }

        return [
            'authorization_url' => $checkoutUrl,
            'provider_reference' => isset($body['id']) ? (string) $body['id'] : null,
            'raw' => is_array($body) ? $body : [],
        ];
    }

    public function verifyTransaction(string $reference, ?string $providerReference = null, ?string $secretKey = null): array
    {
        $secret = trim((string) ($secretKey ?? config('services.bachs.secret_key')));
        if ($secret === '') {
            throw new RuntimeException('Bachs secret key is not configured.');
        }

        $lookup = $providerReference ?: $reference;
        $secrets = [$secret, (string) config('services.bachs.secret_key')];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(20)
                ->get($this->baseUrl($secret).'/v1/checkout-sessions/'.urlencode($lookup));
        } catch (Throwable $e) {
            throw new RuntimeException(
                SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
                0,
                $e
            );
        }

        if ($response->failed()) {
            $msg = SecurityHelpers::redactSecrets(
                (string) ($response->json('message') ?? $response->json('error.message') ?? 'Unable to verify Bachs payment.'),
                $secrets
            );
            throw new RuntimeException($msg);
        }

        $data = $response->json('data') ?? $response->json();
        $rawStatus = strtolower((string) ($data['status'] ?? $data['payment_status'] ?? 'pending'));
        $normalizedStatus = match ($rawStatus) {
            'succeeded', 'success', 'paid', 'completed', 'complete' => 'success',
            'failed', 'expired', 'cancelled', 'canceled', 'abandoned' => 'failed',
            default => 'pending',
        };

        // Bachs amounts are in minor units (kobo/cents) when integer; normalize safely
        $amountKobo = (int) ($data['amount'] ?? $data['amount_total'] ?? 0);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));

        return [
            'status' => $normalizedStatus,
            'amount_kobo' => $amountKobo,
            'currency' => $currency,
            'gateway_response' => (string) ($data['status'] ?? $normalizedStatus),
            'customer_code' => isset($data['customer_id']) ? (string) $data['customer_id'] : null,
            'subscription_code' => isset($data['subscription_id']) ? (string) $data['subscription_id'] : null,
            'raw' => is_array($data) ? $data : [],
        ];
    }

    public function verifyWebhookSignature(string $rawPayload, string $signatureHeader, ?string $webhookSecret = null): bool
    {
        $secret = trim((string) ($webhookSecret ?? config('services.bachs.webhook_secret') ?: config('services.bachs.secret_key')));
        if ($secret === '' || trim($signatureHeader) === '') {
            return false;
        }

        // Support both plain hex HMAC-SHA256 and Stripe-style "t=...,v1=..." header formats
        $sig = trim($signatureHeader);
        if (str_contains($sig, 'v1=')) {
            $parts = [];
            foreach (explode(',', $sig) as $kv) {
                $pair = explode('=', trim($kv), 2);
                if (count($pair) === 2) {
                    $parts[$pair[0]] = $pair[1];
                }
            }
            $timestamp = $parts['t'] ?? '';
            $provided = $parts['v1'] ?? '';
            if ($provided === '' || $timestamp === '' || ! ctype_digit($timestamp)) {
                return false;
            }
            if (abs(time() - (int) $timestamp) > self::WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS) {
                return false;
            }
            $signedPayload = "{$timestamp}.{$rawPayload}";
            $expected = hash_hmac('sha256', $signedPayload, $secret);

            return hash_equals($expected, $provided);
        }

        $expected = hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($expected, $sig);
    }
}
