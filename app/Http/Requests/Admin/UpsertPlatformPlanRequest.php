<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpsertPlatformPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $planKey = $this->route('planKey');
        if ($planKey !== null && ! $this->filled('plan_key')) {
            $this->merge(['plan_key' => $planKey]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'plan_key' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:80'],
            'price_kobo' => ['required', 'integer', 'min:0'],
            'monthly_invoices_limit' => ['nullable', 'integer', 'min:1'],
            'team_members_limit' => ['nullable', 'integer', 'min:1'],
            'modules' => ['nullable', 'array'],
            'modules.*' => ['string', 'max:40'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
