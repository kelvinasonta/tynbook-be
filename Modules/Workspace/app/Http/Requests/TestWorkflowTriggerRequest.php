<?php

namespace Modules\Workspace\Http\Requests;

use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TestWorkflowTriggerRequest extends FormRequest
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
            'trigger_event' => ['required', 'string', Rule::in(WorkflowEngineService::SUPPORTED_TRIGGERS)],
            'context' => ['nullable', 'array'],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }
}
