<?php

namespace Modules\Workspace\Actions;

use Modules\Shared\Models\Tenant\WorkflowLog;
use Modules\Shared\Models\Tenant\WorkflowRule;

class RecordWorkflowExecutionAction
{
    /**
     * @param  array<string, mixed>  $context
     * @param  list<string>  $summaries
     */
    public function execute(WorkflowRule $rule, string $event, array $context, array $summaries): void
    {
        WorkflowLog::create([
            'workflow_rule_id' => $rule->id,
            'trigger_event' => $event,
            'subject_type' => isset($context['entity_type']) ? (string) $context['entity_type'] : null,
            'subject_id' => isset($context['entity_id']) ? (int) $context['entity_id'] : null,
            'status' => 'executed',
            'summary' => implode(', ', $summaries) ?: 'Matched with no actions',
            'payload' => $context,
            'executed_at' => now(),
        ]);

        $rule->increment('executions_count');
        $rule->forceFill(['last_triggered_at' => now()])->save();
    }
}
