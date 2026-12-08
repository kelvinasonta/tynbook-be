<?php

namespace Modules\Notifications\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SendCustomEmailRequest extends FormRequest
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
            'type' => ['required', 'in:personal,promotional'],
            'audience' => ['nullable', 'in:single_customer,custom_email,all_customers,selected_customers,custom_list'],
            'customer_id' => ['nullable', 'max:64'],
            'customer_ids' => ['nullable', 'array', 'max:200'],
            'customer_ids.*' => ['max:64'],
            'recipient_email' => ['nullable', 'email', 'max:160'],
            'recipient_name' => ['nullable', 'string', 'max:120'],
            'recipient_emails' => ['nullable', 'array', 'max:200'],
            'recipient_emails.*' => ['email', 'max:160'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:10000'],
        ];
    }
}
