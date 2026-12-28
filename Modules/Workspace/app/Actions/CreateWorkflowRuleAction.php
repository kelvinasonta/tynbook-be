<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Operations\Models\WorkflowRule;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\WorkflowService;

class CreateWorkflowRuleAction
{
    public function __construct(
        private readonly WorkflowService $workflowService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): WorkflowRule
    {
        $this->workflowService->validateActions($business, $validated['actions']);

        $rule = WorkflowRule::create([
            'name' => trim($validated['name']),
            'trigger_event' => $validated['trigger_event'],
            'conditions' => $validated['conditions'] ?? [],
            'actions' => $validated['actions'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'created_by' => $actor->id,
        ]);

        $this->audit->log($business, $actor, 'workflows.rule_created', $rule, [
            'name' => $rule->name,
            'trigger_event' => $rule->trigger_event,
        ], $ip);

        return $rule;
    }
}
