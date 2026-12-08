<?php

namespace Modules\Workspace\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateModulesRequest extends FormRequest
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
            'enabled_modules' => ['required', 'array'],
            'enabled_modules.*' => ['required', 'string', 'max:40'],
        ];
    }
}
