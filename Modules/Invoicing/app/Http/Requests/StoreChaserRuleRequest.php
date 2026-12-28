<?php

namespace Modules\Invoicing\Http\Requests;

use Modules\Notifications\Services\MessagingDispatchService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreChaserRuleRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'event_type' => ['nullable', 'string', 'in:'.implode(',', MessagingDispatchService::EVENTS)],
            'trigger_days_offset' => ['required', 'integer', 'min:-30', 'max:180'],
            'channel' => ['required', 'in:whatsapp,email,sms'],
            'template_body' => ['required', 'string', 'max:1000'],
            'whatsapp_template_name' => ['nullable', 'string', 'max:120'],
            'whatsapp_template_language' => ['nullable', 'string', 'max:20'],
            'is_active' => ['nullable', 'boolean'],
            'fallback_enabled' => ['nullable', 'boolean'],
            'fallback_after_hours' => ['nullable', 'integer', 'min:1', 'max:72'],
            'fallback_channel' => ['nullable', 'in:sms,email,both'],
            'bundle_overdue_statements' => ['nullable', 'boolean'],
            'use_adaptive_timing' => ['nullable', 'boolean'],
        ];
    }
}
