<?php

namespace Modules\Customers\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomerCommunicationPreferencesRequest extends FormRequest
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
            'opt_out' => ['nullable', 'boolean'],
            'channels' => ['nullable', 'array'],
            'channels.email' => ['nullable', 'boolean'],
            'channels.whatsapp' => ['nullable', 'boolean'],
            'channels.sms' => ['nullable', 'boolean'],
            'preferred_channel' => ['nullable', 'in:email,whatsapp,sms'],
        ];
    }
}
