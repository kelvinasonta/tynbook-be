<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\WorkflowRule;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteWorkflowRuleAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, int $ruleId, ?string $ip): void
    {
        $rule = WorkflowRule::findOrFail($ruleId);
        $meta = [
            'name' => $rule->name,
            'trigger_event' => $rule->trigger_event,
        ];
        $rule->delete();

        $this->audit->log($business, $actor, 'workflows.rule_deleted', null, $meta, $ip);
    }
}
