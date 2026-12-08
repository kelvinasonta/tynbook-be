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
            'stages' => ['required', 'array', 'min:1', 'max:6'],
            'stages.*.label' => ['required', 'string', 'max:120'],
            'stages.*.role_slug' => ['nullable', 'string', 'max:80'],
            'stages.*.user_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
