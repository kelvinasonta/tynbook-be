<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IssueCreditNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'amount_kobo' => ['required', 'integer', 'min:1'],
            'vat_kobo' => ['nullable', 'integer', 'min:0'],
            'wht_kobo' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
