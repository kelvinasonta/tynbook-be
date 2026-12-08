<?php

namespace Modules\Operations\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpsertEmployeeProfileRequest extends FormRequest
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
            'department_id' => ['nullable', 'integer', 'min:1'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'employee_code' => ['nullable', 'string', 'max:40'],
            'employment_type' => ['nullable', 'in:full_time,part_time,contract,intern'],
            'phone' => ['nullable', 'string', 'max:40'],
            'joined_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
