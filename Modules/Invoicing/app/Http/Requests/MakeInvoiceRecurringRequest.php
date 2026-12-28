<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MakeInvoiceRecurringRequest extends FormRequest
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
            'title' => ['nullable', 'string', 'max:160'],
            'frequency' => ['required', 'in:weekly,monthly,quarterly,yearly,custom'],
            'custom_interval_days' => ['nullable', 'required_if:frequency,custom', 'integer', 'min:1', 'max:365'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'due_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'auto_send_email' => ['nullable', 'boolean'],
            'send_reminders' => ['nullable', 'boolean'],
        ];
    }
}
