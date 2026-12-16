<?php

namespace Modules\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class ForgotPasswordRequest extends FormRequest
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
            'email' => ['required', 'email', 'max:255']
        ];
    }


    public function messages()
    {
        return [
            'email.required' => 'Email is required',
            'email.email' => 'Email is invalid'
        ];
    }


    public function attributes()
    {
        return [
            'email' => 'Email'
        ];
    }
}
