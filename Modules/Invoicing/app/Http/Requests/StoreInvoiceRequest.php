<?php

namespace Modules\Invoicing\Http\Requests;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $businessId = $this->resolveScopedBusinessId();

        return [
            'customer_id' => [
                'required',
                'integer',
                Rule::exists('customers', 'id')->where('business_id', $businessId),
            ],
            'template_id' => [
                'nullable',
                'integer',
                Rule::exists('document_templates', 'id')->where('business_id', $businessId),
            ],
            'document_type' => ['nullable', 'in:invoice,quotation,proforma'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'discount_type' => ['nullable', 'in:none,fixed,percent'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_kobo' => ['nullable', 'integer', 'min:0'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'wht_category' => ['nullable', 'string', 'max:80'],
            'lpo_number' => ['nullable', 'string', 'max:100'],
            'internal_approval_ref' => ['nullable', 'string', 'max:100'],
            'payment_instructions' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'mark_sent' => ['nullable', 'boolean'],
            'scheduled_send_at' => ['nullable', 'date', 'after:now'],
            'chaser_paused' => ['nullable', 'boolean'],
            'send_channels' => ['nullable', 'array'],
            'send_channels.*' => ['in:email,whatsapp,sms'],
            'credit_override' => ['nullable', 'boolean'],
            'credit_override_reason' => ['nullable', 'string', 'max:500'],
            'request_owner_approval' => ['nullable', 'boolean'],
            'early_discount_enabled' => ['nullable', 'boolean'],
            'early_discount_rate' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'early_discount_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'late_fee_enabled' => ['nullable', 'boolean'],
            'late_fee_type' => ['nullable', 'in:percent,fixed'],
            'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'late_fee_fixed_kobo' => ['nullable', 'integer', 'min:0'],
            'late_fee_grace_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'late_fee_max_kobo' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.catalog_item_id' => ['nullable', 'integer'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.unit_price_kobo' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'items.*.tax_treatment' => ['nullable', 'in:taxable,zero_rated,exempt'],
            'items.*.vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:32'],
            'items.*.discount_kobo' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function resolveScopedBusinessId(): int
    {
        $user = $this->user();
        if (! $user instanceof User || $user->is_suspended) {
            return 0;
        }

        $headerOrgId = $this->header('X-Organization-Id') ?? $this->header('X-Business-Id');

        if ($headerOrgId !== null && $headerOrgId !== '') {
            $rawOrgId = trim((string) $headerOrgId);
            if (Str::isUuid($rawOrgId) || Str::isUlid($rawOrgId)) {
                $business = Business::where('uuid', $rawOrgId)->first();
            } elseif (ctype_digit($rawOrgId)) {
                $business = Business::find((int) $rawOrgId);
            } else {
                return 0;
            }

            if ($business && $user->belongsToBusiness($business->id) && $business->status === 'active') {
                return $business->id;
            }

            return 0;
        }

        $active = $user->activeBusiness();

        return ($active && $active->status === 'active') ? $active->id : 0;
    }
}
