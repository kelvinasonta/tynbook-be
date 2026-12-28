<?php

namespace Modules\Assistant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendCopilotMessageRequest extends FormRequest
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
            'text' => ['nullable', 'string', 'max:2000'],
            'action_id' => ['nullable', 'string', 'max:256'],
            'action_label' => ['nullable', 'string', 'max:120'],
            'current_page' => ['nullable', 'string', 'max:255'],
            'audio' => ['nullable', 'file', 'max:10240'],
            'document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ];
    }
}
