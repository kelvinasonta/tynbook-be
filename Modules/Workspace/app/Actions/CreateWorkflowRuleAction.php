<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\WorkflowRule;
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
        foreach ($validated['actions'] as $index => $action) {
            if (! empty($action['user_id'])) {
                $this->workflowService->ensureBusinessMember($business, (int) $action['user_id'], "actions.{$index}.user_id");
            }
            if (! empty($action['assignee_id'])) {
                $this->workflowService->ensureBusinessMember($business, (int) $action['assignee_id'], "actions.{$index}.assignee_id");
            }
        }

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
