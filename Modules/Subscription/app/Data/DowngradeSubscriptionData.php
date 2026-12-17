<?php

namespace Modules\Subscription\Data;

final readonly class DowngradeSubscriptionData
{
    public function __construct(
        public string $plan,
        public ?bool $immediate = null,
        public ?string $reason = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== ''
            ? trim((string) $data['reason'])
            : null;

        return new self(
            plan: strtolower(trim((string) $data['plan'])),
            immediate: array_key_exists('immediate', $data) && $data['immediate'] !== null
                ? (bool) $data['immediate']
                : null,
            reason: $reason,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'plan' => $this->plan,
            'reason' => $this->reason,
        ];

        if ($this->immediate !== null) {
            $payload['immediate'] = $this->immediate;
        }

        return $payload;
    }
}
