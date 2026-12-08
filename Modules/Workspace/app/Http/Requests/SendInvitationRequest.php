<?php

namespace Modules\Workspace\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SendInvitationRequest extends FormRequest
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
            'first_name' => ['required_without:name', 'nullable', 'string', 'max:120'],
            'last_name' => ['required_without:name', 'nullable', 'string', 'max:120'],
            'name' => ['required_without:first_name', 'nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'string', 'max:80'],
            'frontend_url' => ['nullable', 'url', 'max:255'],
        ];
    }
}
