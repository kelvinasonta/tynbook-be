<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\WorkflowRule;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class ToggleWorkflowRuleAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, int $ruleId, array $validated, ?string $ip): WorkflowRule
    {
        $rule = WorkflowRule::findOrFail($ruleId);

        $nextState = array_key_exists('is_active', $validated)
            ? (bool) $validated['is_active']
            : ! $rule->is_active;

        $rule->forceFill(['is_active' => $nextState])->save();

        $this->audit->log($business, $actor, 'workflows.rule_toggled', $rule, [
            'name' => $rule->name,
            'is_active' => $rule->is_active,
        ], $ip);

        return $rule->fresh();
    }
}
