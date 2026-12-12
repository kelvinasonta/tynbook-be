<?php

namespace Modules\Auth\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class VerifyEmailRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');
        if (! $email && ($tokenUser = auth('sanctum')->user())) {
            $email = $tokenUser->email;
        }

        if ($email) {
            $this->merge([
                'email' => strtolower(trim((string) $email)),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required_without:token', 'nullable', 'string', 'digits:6'],
            'token' => ['required_without:code', 'nullable', 'string', 'size:64'],
        ];
    }
}
