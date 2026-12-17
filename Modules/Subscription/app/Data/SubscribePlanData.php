<?php

namespace Modules\Subscription\Data;

final readonly class SubscribePlanData
{
    public function __construct(
        public string $plan,
        public string $billing_cycle = 'monthly',
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        $cycle = ($data['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly';

        return new self(
            plan: strtolower(trim((string) $data['plan'])),
            billing_cycle: $cycle,
        );
    }
}
