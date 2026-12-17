<?php

namespace Modules\Subscription\Data;

final readonly class CancelSubscriptionData
{
    public function __construct(
        public bool $immediate = false,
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
            immediate: (bool) ($data['immediate'] ?? false),
            reason: $reason,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'immediate' => $this->immediate,
            'reason' => $this->reason,
        ];
    }
}
