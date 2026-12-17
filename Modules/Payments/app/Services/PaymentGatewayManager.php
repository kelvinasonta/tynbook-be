<?php

namespace Modules\Payments\Services;

use Illuminate\Support\Facades\Schema;
use Modules\Payments\Contracts\PaymentGatewayInterface;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\PlatformSetting;
use RuntimeException;

class PaymentGatewayManager
{
    public const PROVIDER_PAYSTACK = 'paystack';

    public const PROVIDER_BACHS = 'bachs';

    public const PROVIDER_FLUTTERWAVE = 'flutterwave';

    /** @var array<int, string> */
    public const SUPPORTED_PROVIDERS = [
        self::PROVIDER_PAYSTACK,
        self::PROVIDER_BACHS,
        self::PROVIDER_FLUTTERWAVE,
    ];

    public function __construct(
        private readonly PaystackService $paystack,
        private readonly BachsService $bachs,
        private readonly FlutterwaveService $flutterwave,
    ) {}

    /**
     * Resolve the active payment provider: PlatformSetting ('active_payment_provider') takes precedence
     * over env PAYMENT_PROVIDER so admins can switch live without redeploying.
     */
    public function activeProviderKey(): string
    {
        try {
            if (Schema::hasTable('platform_settings')) {
                $setting = PlatformSetting::where('key', 'active_payment_provider')->first();
                $fromDb = is_array($setting?->value)
                    ? (string) ($setting->value['provider'] ?? '')
                    : (string) ($setting?->value ?? '');
                $normalized = strtolower(trim($fromDb));
                if (in_array($normalized, self::SUPPORTED_PROVIDERS, true)) {
                    return $normalized;
                }
            }
        } catch (\Throwable) {
            // Fall back to config if DB is unavailable
        }

        $fromEnv = strtolower(trim((string) config('services.payment_provider', self::PROVIDER_PAYSTACK)));

        return in_array($fromEnv, self::SUPPORTED_PROVIDERS, true)
            ? $fromEnv
            : self::PROVIDER_PAYSTACK;
    }

    public function setActiveProvider(string $providerKey): string
    {
        $normalized = strtolower(trim($providerKey));
        if (! in_array($normalized, self::SUPPORTED_PROVIDERS, true)) {
            throw new RuntimeException("Unsupported payment provider: {$providerKey}");
        }

        PlatformSetting::updateOrCreate(
            ['key' => 'active_payment_provider'],
            ['value' => ['provider' => $normalized], 'group' => 'payments']
        );

        return $normalized;
    }

    public function resolve(?string $providerKey = null): PaymentGatewayInterface
    {
        $key = $providerKey !== null && trim($providerKey) !== ''
            ? strtolower(trim($providerKey))
            : $this->activeProviderKey();

        return match ($key) {
            self::PROVIDER_BACHS => $this->bachs,
            self::PROVIDER_FLUTTERWAVE => $this->flutterwave,
            self::PROVIDER_PAYSTACK => $this->paystackAdapter(),
            default => throw new RuntimeException("Unsupported payment provider: {$key}"),
        };
    }

    /**
     * @return array<int, array{key: string, label: string, configured: bool, active: bool}>
     */
    public function availableProviders(): array
    {
        $active = $this->activeProviderKey();

        return [
            [
                'key' => self::PROVIDER_PAYSTACK,
                'label' => 'Paystack',
                'configured' => $this->paystack->isConfigured(),
                'active' => $active === self::PROVIDER_PAYSTACK,
            ],
            [
                'key' => self::PROVIDER_BACHS,
                'label' => 'Bachs',
                'configured' => $this->bachs->isConfigured(),
                'active' => $active === self::PROVIDER_BACHS,
            ],
            [
                'key' => self::PROVIDER_FLUTTERWAVE,
                'label' => 'Flutterwave',
                'configured' => $this->flutterwave->isConfigured(),
                'active' => $active === self::PROVIDER_FLUTTERWAVE,
            ],
        ];
    }

    public function paystack(): PaystackService
    {
        return $this->paystack;
    }

    public function bachs(): BachsService
    {
        return $this->bachs;
    }

    public function flutterwave(): FlutterwaveService
    {
        return $this->flutterwave;
    }

    public function redactError(string $message): string
    {
        return SecurityHelpers::redactSecrets($message, [
            (string) config('services.paystack.secret_key'),
            (string) config('services.bachs.secret_key'),
            (string) config('services.flutterwave.secret_key'),
        ]);
    }

    private function paystackAdapter(): PaymentGatewayInterface
    {
        $paystack = $this->paystack;

        return new class($paystack) implements PaymentGatewayInterface
        {
            public function __construct(private readonly PaystackService $paystack) {}

            public function key(): string
            {
                return PaymentGatewayManager::PROVIDER_PAYSTACK;
            }

            public function label(): string
            {
                return 'Paystack';
            }

            public function isConfigured(): bool
            {
                return $this->paystack->isConfigured();
            }

            public function initializeCheckout(array $params): array
            {
                $payload = [
                    'email' => $params['email'],
                    'amount' => (int) $params['amount_kobo'],
                    'reference' => $params['reference'],
                    'callback_url' => $params['callback_url'],
                    'metadata' => $params['metadata'] ?? [],
                ];

                $planCode = ($params['billing_cycle'] ?? 'monthly') === 'monthly' && ! empty($params['plan'])
                    ? $this->paystack->planCodeFor((string) $params['plan'])
                    : null;
                if ($planCode !== null) {
                    $payload['plan'] = $planCode;
                }

                $data = $this->paystack->initializeTransaction($payload);

                return [
                    'authorization_url' => (string) ($data['authorization_url'] ?? ''),
                    'provider_reference' => (string) ($data['reference'] ?? $params['reference']),
                    'raw' => is_array($data) ? $data : [],
                ];
            }

            public function verifyTransaction(string $reference, ?string $providerReference = null): array
            {
                $data = $this->paystack->verifyTransaction($reference);
                $rawStatus = strtolower((string) ($data['status'] ?? 'pending'));
                $normalized = match ($rawStatus) {
                    'success' => 'success',
                    'failed', 'abandoned', 'reversed' => 'failed',
                    default => 'pending',
                };

                return [
                    'status' => $normalized,
                    'amount_kobo' => (int) ($data['amount'] ?? 0),
                    'currency' => strtoupper((string) ($data['currency'] ?? 'NGN')),
                    'gateway_response' => (string) ($data['gateway_response'] ?? $rawStatus),
                    'customer_code' => isset($data['customer']['customer_code']) ? (string) $data['customer']['customer_code'] : null,
                    'subscription_code' => isset($data['subscription_code']) ? (string) $data['subscription_code'] : null,
                    'raw' => is_array($data) ? $data : [],
                ];
            }
        };
    }
}
