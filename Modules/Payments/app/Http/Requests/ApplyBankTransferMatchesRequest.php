<?php

namespace Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApplyBankTransferMatchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'matches' => ['required', 'array', 'min:1', 'max:50'],
            'matches.*.invoice_id' => ['required', 'integer', 'gt:0'],
            'matches.*.amount_kobo' => ['required', 'integer', 'gt:0'],
            'matches.*.sender_account_number' => ['nullable', 'string', 'max:24'],
            'matches.*.sender_name' => ['nullable', 'string', 'max:255'],
            'matches.*.reference' => ['nullable', 'string', 'max:120'],
            'matches.*.narration' => ['nullable', 'string', 'max:500'],
            'matches.*.paid_at' => ['nullable', 'string', 'max:64'],
            'matches.*.save_account_to_customer' => ['nullable', 'boolean'],
        ];
    }
}
