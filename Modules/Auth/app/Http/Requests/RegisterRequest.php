<?php

namespace Modules\Auth\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Override;

class RegisterRequest extends FormRequest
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
        $updates = [];

        if ($this->has('email')) {
            $updates['email'] = strtolower(trim((string) $this->input('email')));
        }

        if (! $this->filled('first_name') && ! $this->filled('last_name') && $this->filled('name')) {
            $parts = preg_split('/\s+/', trim((string) $this->input('name')), 2) ?: [];
            $updates['first_name'] = $parts[0] ?? '';
            $updates['last_name'] = $parts[1] ?? ($parts[0] ?? '');
        }

        if ($updates !== []) {
            $this->merge($updates);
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
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults()],
            //'password' => ['required', 'string', 'min:6', 'regex:/^(?=.*?[A-Z])(?=.*?[a-z])(?=.*?[0-9])(?=.*?[#?!@$%^&*-]).{6,}$/'],
            'business_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
        ];
    }


    public function messages()
    {
        return [
            'first_name.required' => 'First name is required',
            'last_name.required' => 'Last name is required',

            'email.required' => 'Email is required',
            'email.email' => 'Email is invalid',
            'password.required' => 'Password is required',

            'business_name.required' => 'Business name is required',

            //'password.min' => 'Password must be at least 6 characters',
            //'password.regex' => 'Password must contain at least one uppercase letter, one lowercase letter, one number, and one special character'
        ];
    }

    public function attributes(): array
    {
        return [
            'first_name' => 'First name',
            'last_name' => 'Last name',
            'email' => 'Business name ',
            'business_name' => 'Email',
            'password' => 'Password'
        ];
    }
}
