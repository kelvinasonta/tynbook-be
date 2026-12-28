<?php

namespace Modules\Notifications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendTestWhatsAppRequest extends FormRequest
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
            'to_phone' => ['required', 'string', 'max:32'],
            'message' => ['nullable', 'string', 'max:500'],
        ];
    }
}
