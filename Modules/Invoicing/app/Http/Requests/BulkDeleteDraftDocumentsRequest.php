<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class BulkDeleteDraftDocumentsRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ((is_int($value) && $value >= 1) || (is_string($value) && ctype_digit($value) && (int) $value >= 1)) {
                        return;
                    }
                    if (is_string($value) && (Str::isUuid($value) || Str::isUlid($value))) {
                        return;
                    }
                    $fail("The {$attribute} field must be a valid document ID or UUID.");
                },
            ],
        ];
    }
}
