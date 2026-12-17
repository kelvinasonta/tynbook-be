<?php

namespace Modules\Customers\Data;

final readonly class CreditCheckData
{
    public function __construct(
        public int $proposedAmountKobo,
        public ?int $excludeInvoiceId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            proposedAmountKobo: (int) $data['proposed_amount_kobo'],
            excludeInvoiceId: isset($data['exclude_invoice_id']) ? (int) $data['exclude_invoice_id'] : null,
        );
    }
}
