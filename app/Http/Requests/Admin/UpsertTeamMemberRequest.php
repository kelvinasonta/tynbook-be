<?php

namespace App\Http\Requests\Admin;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpsertTeamMemberRequest extends FormRequest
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
        $safeUrlRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            $str = trim((string) $value);
            if (preg_match('/[\r\n\0]/', $str) === 1) {
                $fail("The {$attribute} contains invalid characters.");

                return;
            }
            if (str_starts_with($str, '/')) {
                if (str_starts_with($str, '//')) {
                    $fail("The {$attribute} must be a valid relative path or http(s) URL.");
                }

                return;
            }
            $scheme = strtolower((string) parse_url($str, PHP_URL_SCHEME));
            if (! in_array($scheme, ['https', 'http'], true) || filter_var($str, FILTER_VALIDATE_URL) === false) {
                $fail("The {$attribute} must be a relative path starting with / or an http(s) URL.");
            }
        };

        return [
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', 'string', 'max:140'],
            'bio' => ['required', 'string', 'max:600'],
            'image_url' => ['nullable', 'string', 'max:500', $safeUrlRule],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
