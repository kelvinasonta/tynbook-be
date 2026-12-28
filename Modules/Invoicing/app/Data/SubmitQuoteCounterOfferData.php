<?php

namespace Modules\Invoicing\Data;

use Modules\Invoicing\Http\Requests\SubmitQuoteCounterOfferRequest;

readonly class SubmitQuoteCounterOfferData
{
    public function __construct(
        public string $notes,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(SubmitQuoteCounterOfferRequest $request): self
    {
        return new self(
            notes: (string) $request->validated('notes'),
            ipAddress: $request->ip(),
        );
    }
}
