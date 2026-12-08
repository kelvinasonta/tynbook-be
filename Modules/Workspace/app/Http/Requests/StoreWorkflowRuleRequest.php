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
            'conditions.category' => ['nullable', 'string', 'max:80'],
            'conditions.stage' => ['nullable', 'string', 'max:64'],
            'actions' => ['required', 'array', 'min:1'],
            'actions.*.type' => ['required', 'string', Rule::in(['send_in_app_notification', 'create_task', 'log_activity', 'send_email'])],
            'actions.*.title' => ['nullable', 'string', 'max:180'],
            'actions.*.body' => ['nullable', 'string', 'max:2000'],
            'actions.*.severity' => ['nullable', 'in:info,success,warning,critical'],
            'actions.*.action_url' => ['nullable', 'string', 'max:255'],
            'actions.*.priority' => ['nullable', 'in:low,medium,high,urgent'],
            'actions.*.subject' => ['nullable', 'string', 'max:180'],
            'actions.*.description' => ['nullable', 'string', 'max:1000'],
            'actions.*.user_id' => ['nullable', 'integer', 'min:1'],
            'actions.*.assignee_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
