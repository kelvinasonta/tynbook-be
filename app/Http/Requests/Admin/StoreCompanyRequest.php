<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreCompanyRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'industry' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:500'],
            'rc_number' => ['nullable', 'string', 'max:64'],
            'tin' => ['nullable', 'string', 'max:64'],
            'plan' => ['nullable', 'in:starter,growth,business'],
            'subscription_status' => ['nullable', 'in:active,trialing,grace_period,cancelled,expired,inactive'],
            'enabled_modules' => ['nullable', 'array'],
            'enabled_modules.*' => ['string', 'max:40'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'owner_email' => ['required_without:owner_id', 'nullable', 'email', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'owner_password' => ['nullable', 'string', 'min:8'],
        ];
    }
}
