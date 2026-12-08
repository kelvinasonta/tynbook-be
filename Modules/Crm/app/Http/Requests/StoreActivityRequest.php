<?php

namespace Modules\Crm\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreActivityRequest extends FormRequest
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
            'entity_type' => ['required', 'in:lead,deal,customer'],
            'entity_id' => ['required', 'integer', 'min:1'],
            'activity_type' => ['required', 'in:note,call,email,meeting,follow_up'],
            'subject' => ['required', 'string', 'max:180'],
            'body' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['nullable', 'date'],
            'completed_at' => ['nullable', 'date'],
        ];
    }
}
