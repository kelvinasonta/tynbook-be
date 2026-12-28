<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Operations\Models\WorkflowRule;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\WorkflowService;

class UpdateWorkflowRuleAction
{
    public function __construct(
        private readonly WorkflowService $workflowService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, int $ruleId, array $validated, ?string $ip): WorkflowRule
    {
        $rule = WorkflowRule::findOrFail($ruleId);
        $this->workflowService->validateActions($business, $validated['actions']);

        $rule->update([
            'name' => trim((string) $validated['name']),
            'trigger_event' => (string) $validated['trigger_event'],
            'conditions' => $validated['conditions'] ?? [],
            'actions' => $validated['actions'],
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $rule->is_active,
        ]);

        $this->audit->log($business, $actor, 'workflows.rule_updated', $rule, [
            'name' => $rule->name,
            'trigger_event' => $rule->trigger_event,
        ], $ip);

        return $rule->fresh();
    }
}
