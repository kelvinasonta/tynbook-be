<?php

namespace Modules\Crm\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreLeadRequest extends FormRequest
{
    public const STAGES = [
        'new',
        'contacted',
        'qualified',
        'proposal',
        'negotiation',
        'converted',
        'lost',
        'disqualified',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'company_name' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'max:64'],
            'stage' => ['nullable', 'in:'.implode(',', self::STAGES)],
            'estimated_value_kobo' => ['nullable', 'integer', 'min:0'],
            'assigned_to' => ['nullable', 'integer'],
            'follow_up_at' => ['nullable', 'date'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
