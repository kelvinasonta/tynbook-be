<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ReplyContactSubmissionRequest extends FormRequest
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
            'subject' => ['nullable', 'string', 'max:220'],
            'body' => ['required', 'string', 'min:3', 'max:20000'],
            'account_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
