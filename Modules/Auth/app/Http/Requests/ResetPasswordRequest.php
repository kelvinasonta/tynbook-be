<?php

namespace Modules\Auth\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ResetPasswordRequest extends FormRequest
{

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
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
            'token' => ['required', 'string', 'min:16', 'max:255'],
            //'password' => ['required', 'string', 'min:6', 'regex:/^(?=.*?[A-Z])(?=.*?[a-z])(?=.*?[0-9])(?=.*?[#?!@$%^&*-]).{6,}$/'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }


    public function messages()
    {
        return [
            'email.required' => 'Email is required',
            'email.email' => 'Email is invalid'
            //'password.min' => 'Password must be at least 6 characters',
            //'password.regex' => 'Password must contain at least one uppercase letter, one lowercase letter, one number, and one special character'
        ];
    }


    public function attributes()
    {
        return [
            'email' => 'Email',
            'token' => 'Token',
            'password' => 'Password'
        ];
    }
}
