<?php

namespace Modules\Invoicing\Data;

use Modules\Invoicing\Http\Requests\AcceptQuoteSignatureRequest;

readonly class AcceptQuoteSignatureData
{
    public function __construct(
        public string $signatureName,
        public ?string $signatureTitle = null,
        public ?string $lpoNumber = null,
        public ?bool $autoConvert = null,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(AcceptQuoteSignatureRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            signatureName: (string) $validated['signature_name'],
            signatureTitle: isset($validated['signature_title']) ? (string) $validated['signature_title'] : null,
            lpoNumber: isset($validated['lpo_number']) ? (string) $validated['lpo_number'] : null,
            autoConvert: array_key_exists('auto_convert', $validated) && $validated['auto_convert'] !== null
                ? (bool) $validated['auto_convert']
                : null,
            ipAddress: $request->ip(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'signature_name' => $this->signatureName,
            'signature_title' => $this->signatureTitle,
            'lpo_number' => $this->lpoNumber,
            'auto_convert' => $this->autoConvert,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
