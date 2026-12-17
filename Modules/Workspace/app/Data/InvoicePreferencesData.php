<?php

namespace Modules\Workspace\Data;

final readonly class InvoicePreferencesData
{
    public function __construct(
        public bool $enable_discount,
        public bool $enable_wht,
        public bool $enable_lpo_number,
        public bool $enable_approval_ref,
        public bool $enable_wht_category,
        public ?bool $enable_per_item_vat = null,
        public ?bool $enable_nrs_einvoicing = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            enable_discount: (bool) $data['enable_discount'],
            enable_wht: (bool) $data['enable_wht'],
            enable_lpo_number: (bool) $data['enable_lpo_number'],
            enable_approval_ref: (bool) $data['enable_approval_ref'],
            enable_wht_category: (bool) $data['enable_wht_category'],
            enable_per_item_vat: array_key_exists('enable_per_item_vat', $data) ? (bool) $data['enable_per_item_vat'] : null,
            enable_nrs_einvoicing: array_key_exists('enable_nrs_einvoicing', $data) ? (bool) $data['enable_nrs_einvoicing'] : null,
        );
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        $payload = [
            'enable_discount' => $this->enable_discount,
            'enable_wht' => $this->enable_wht,
            'enable_lpo_number' => $this->enable_lpo_number,
            'enable_approval_ref' => $this->enable_approval_ref,
            'enable_wht_category' => $this->enable_wht_category,
        ];

        if ($this->enable_per_item_vat !== null) {
            $payload['enable_per_item_vat'] = $this->enable_per_item_vat;
        }

        if ($this->enable_nrs_einvoicing !== null) {
            $payload['enable_nrs_einvoicing'] = $this->enable_nrs_einvoicing;
        }

        return $payload;
    }
}
