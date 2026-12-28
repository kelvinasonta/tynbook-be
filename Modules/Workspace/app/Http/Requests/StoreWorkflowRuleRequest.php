<?php

namespace Modules\Workspace\Http\Requests;

use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWorkflowRuleRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:160'],
            'trigger_event' => ['required', 'string', Rule::in(WorkflowEngineService::SUPPORTED_TRIGGERS)],
            'conditions' => ['nullable', 'array'],
            'conditions.min_amount_kobo' => ['nullable', 'integer', 'min:0'],
            'conditions.max_amount_kobo' => ['nullable', 'integer', 'min:0'],
            'conditions.category' => ['nullable', 'string', 'max:80'],
            'conditions.stage' => ['nullable', 'string', 'max:64'],
            'conditions.currency' => ['nullable', 'string', 'max:10'],
            'conditions.payment_method' => ['nullable', 'string', 'max:64'],
            'conditions.min_days_overdue' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'conditions.contains_text' => ['nullable', 'string', 'max:120'],
            'actions' => ['required', 'array', 'min:1', 'max:10'],
            'actions.*.type' => ['required', 'string', Rule::in(['send_in_app_notification', 'create_task', 'log_activity', 'send_email', 'send_webhook'])],
            'actions.*.title' => ['nullable', 'string', 'max:180'],
            'actions.*.body' => ['nullable', 'string', 'max:2000'],
            'actions.*.severity' => ['nullable', 'in:info,success,warning,critical'],
            'actions.*.action_url' => ['nullable', 'string', 'max:255'],
            'actions.*.priority' => ['nullable', 'in:low,medium,high,urgent'],
            'actions.*.due_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'actions.*.activity_type' => ['nullable', 'in:follow_up,call,email,meeting,note'],
            'actions.*.subject' => ['nullable', 'string', 'max:180'],
            'actions.*.description' => ['nullable', 'string', 'max:1000'],
            'actions.*.recipient_email' => ['nullable', 'email', 'max:160'],
            'actions.*.webhook_url' => ['nullable', 'url', 'max:500'],
            'actions.*.user_id' => ['nullable', 'integer', 'min:1'],
            'actions.*.assignee_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
