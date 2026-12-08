<?php

namespace Modules\Workspace\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMemberPermissionsRequest extends FormRequest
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
            'grant' => ['present', 'array'],
            'grant.*' => ['string'],
            'revoke' => ['present', 'array'],
            'revoke.*' => ['string'],
        ];
    }
}
