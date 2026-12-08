<?php

namespace Modules\Subscription\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SubscribeBillingRequest extends FormRequest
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
            'plan' => ['required', 'in:starter,business,enterprise,growth'],
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
        ];
    }
}
