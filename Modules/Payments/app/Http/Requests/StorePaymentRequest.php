<?php

namespace Modules\Payments\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePaymentRequest extends FormRequest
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
        return [
            'amount_kobo' => ['required', 'integer', 'gt:0'],
            'method' => ['required', 'in:bank_transfer,paystack,bachs,flutterwave,pos,cash'],
            'reference' => ['nullable', 'string', 'max:120'],
            'payer_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'paid_at' => ['nullable', 'date'],
            'frontend_url' => ['nullable', 'url', 'max:500'],
        ];
    }
}
