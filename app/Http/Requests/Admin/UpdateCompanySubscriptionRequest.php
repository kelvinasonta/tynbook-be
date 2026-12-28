<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCompanySubscriptionRequest extends FormRequest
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
            'plan' => ['sometimes', 'required', 'in:starter,growth,business,enterprise'],
            'subscription_status' => ['sometimes', 'required', 'in:active,trialing,grace_period,cancelled,expired,inactive'],
            'plan_renews_at' => ['nullable', 'date'],
            'enabled_modules' => ['sometimes', 'required', 'array'],
            'enabled_modules.*' => ['string', 'max:40'],
        ];
    }
}
