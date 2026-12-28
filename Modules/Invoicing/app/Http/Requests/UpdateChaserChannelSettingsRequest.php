<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateChaserChannelSettingsRequest extends FormRequest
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
            'whatsapp_mode' => ['nullable', 'in:auto,platform_default,custom'],
            'whatsapp_token' => ['nullable', 'string', 'max:1000'],
            'clear_whatsapp_token' => ['nullable', 'boolean'],
            'whatsapp_app_secret' => ['nullable', 'string', 'max:500'],
            'clear_whatsapp_app_secret' => ['nullable', 'boolean'],
            'whatsapp_phone_number_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'whatsapp_api_version' => ['nullable', 'regex:/^v\d+\.\d+$/'],
            'whatsapp_template_namespace' => ['nullable', 'string', 'max:120'],
            'owner_daily_brief_enabled' => ['nullable', 'boolean'],
            'owner_daily_brief_hour' => ['nullable', 'integer', 'min:0', 'max:23'],
            'owner_daily_brief_timezone' => ['nullable', 'timezone:all'],
            'termii_api_key' => ['nullable', 'string', 'max:500'],
            'clear_termii_key' => ['nullable', 'boolean'],
            'termii_sender_id' => ['nullable', 'string', 'max:32'],
            'termii_channel' => ['nullable', 'in:generic,dnd,whatsapp'],
            'notification_preferences' => ['nullable', 'array'],
            'notification_preferences.channels' => ['nullable', 'array'],
            'notification_preferences.channels.*' => ['boolean'],
            'notification_preferences.events' => ['nullable', 'array'],
            'notification_preferences.events.*' => ['boolean'],
        ];
    }
}
