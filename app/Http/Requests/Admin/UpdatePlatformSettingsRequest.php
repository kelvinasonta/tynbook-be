<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePlatformSettingsRequest extends FormRequest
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
            'key' => ['required_without_all:settings,active_payment_provider', 'nullable', 'string', 'max:80'],
            'value' => ['nullable'],
            'settings' => ['required_without_all:key,active_payment_provider', 'nullable', 'array'],
            'active_payment_provider' => ['nullable', 'in:paystack,bachs,flutterwave'],
        ];
    }
}
