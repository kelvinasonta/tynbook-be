<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class SendAdminMailboxEmailRequest extends FormRequest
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
        return [
            'account_id' => ['nullable', 'string', 'max:64'],
            'to' => ['required', 'email', 'max:180'],
            'cc' => ['nullable', 'email', 'max:180'],
            'subject' => ['required', 'string', 'max:250'],
            'body' => ['required', 'string', 'max:50000'],
            'in_reply_to' => ['nullable', 'string', 'max:300'],
        ];
    }
}
