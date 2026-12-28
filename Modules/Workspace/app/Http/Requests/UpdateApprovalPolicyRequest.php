<?php

namespace Modules\Workspace\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateApprovalPolicyRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],
            'min_amount_kobo' => ['required', 'integer', 'min:0'],
            'require_maker_checker' => ['required', 'boolean'],
            'solo_fallback_enabled' => ['sometimes', 'boolean'],
            'min_approvers_for_dual_control' => ['sometimes', 'integer', 'min:2', 'max:50'],
            'stages' => ['required', 'array', 'min:1', 'max:6'],
            'stages.*.label' => ['required', 'string', 'max:120'],
            'stages.*.role_slug' => ['nullable', 'string', 'max:80'],
            'stages.*.role_slugs' => ['nullable', 'array', 'max:20'],
            'stages.*.role_slugs.*' => ['string', 'max:80'],
            'stages.*.required_permission' => ['nullable', 'string', 'max:80'],
            'stages.*.user_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
