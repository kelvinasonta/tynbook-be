<?php

namespace Modules\Subscription\Data;

final readonly class CheckoutSubscriptionData
{
    public function __construct(
        public string $plan,
        public string $billing_cycle = 'monthly',
        public ?string $provider = null,
        public ?string $callback_url = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        $cycle = ($data['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly';
        $provider = isset($data['provider']) && trim((string) $data['provider']) !== ''
            ? strtolower(trim((string) $data['provider']))
            : null;
        $callbackUrl = isset($data['callback_url']) && trim((string) $data['callback_url']) !== ''
            ? trim((string) $data['callback_url'])
            : null;

        return new self(
            plan: strtolower(trim((string) $data['plan'])),
            billing_cycle: $cycle,
            provider: $provider,
            callback_url: $callbackUrl,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plan' => $this->plan,
            'billing_cycle' => $this->billing_cycle,
            'provider' => $this->provider,
            'callback_url' => $this->callback_url,
        ];
    }
}
