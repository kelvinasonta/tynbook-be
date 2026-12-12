<?php

namespace Modules\Subscription\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CheckoutBillingRequest extends FormRequest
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
            'plan' => ['required', 'in:starter,growth,business,enterprise'],
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
            'provider' => ['nullable', 'in:paystack,bachs,flutterwave'],
            'callback_url' => ['nullable', 'url', 'max:500'],
        ];
    }
}
