<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpsertGlobalTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $slug = $this->route('slug');
        if ($slug !== null && ! $this->filled('slug')) {
            $this->merge(['slug' => $slug]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9_.-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'channel' => ['required', 'in:email,whatsapp,sms,in_app'],
            'event_key' => ['required', 'string', 'max:80'],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
