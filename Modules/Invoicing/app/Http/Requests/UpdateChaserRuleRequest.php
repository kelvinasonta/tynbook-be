<?php

namespace Modules\Invoicing\Http\Requests;

use Modules\Notifications\Services\MessagingDispatchService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateChaserRuleRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:120'],
            'event_type' => ['sometimes', 'string', 'in:'.implode(',', MessagingDispatchService::EVENTS)],
            'trigger_days_offset' => ['sometimes', 'integer', 'min:-30', 'max:180'],
            'channel' => ['sometimes', 'in:whatsapp,email,sms'],
            'template_body' => ['sometimes', 'string', 'max:1000'],
            'whatsapp_template_name' => ['nullable', 'string', 'max:120'],
            'whatsapp_template_language' => ['nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
            'fallback_enabled' => ['sometimes', 'boolean'],
            'fallback_after_hours' => ['sometimes', 'integer', 'min:1', 'max:72'],
            'fallback_channel' => ['sometimes', 'in:sms,email,both'],
            'bundle_overdue_statements' => ['sometimes', 'boolean'],
            'use_adaptive_timing' => ['sometimes', 'boolean'],
        ];
    }
}
