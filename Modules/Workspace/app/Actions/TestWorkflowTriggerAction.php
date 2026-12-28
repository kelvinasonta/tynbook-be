<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Operations\Models\WorkflowLog;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\WorkflowEngineService;
use Modules\Workspace\Services\WorkflowService;

class TestWorkflowTriggerAction
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
        private readonly WorkflowService $workflowService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ip): array
    {
        $event = $validated['trigger_event'];
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $sampleContext = array_merge([
            'title' => 'Sample Workflow Item',
            'amount' => 'NGN 50,000.00',
            'amount_kobo' => 5000000,
            'reference' => 'TEST-REF-001',
            'invoice_number' => 'INV-TEST-001',
            'item_name' => 'Sample Stock Item',
            'sku' => 'SKU-TEST-001',
            'quantity' => 2,
            'reorder_level' => 5,
            'task_title' => 'Sample Operations Task',
            'stage_label' => 'Finance Review',
            'hours_pending' => 26,
            'actor_name' => $actor->name,
            'notify_user_id' => $actor->id,
            'test_mode' => true,
        ], $validated['context'] ?? []);

        if ($dryRun) {
            return $this->workflowService->dryRunTrigger($event, $sampleContext);
        }

        $executedCount = $this->workflows->trigger($business, $event, $sampleContext, $actor);

        $logs = $executedCount > 0
            ? WorkflowLog::with('rule:id,name,trigger_event')
                ->where('trigger_event', $event)
                ->latest('id')
                ->limit($executedCount)
                ->get()
            : collect();

        $this->audit->log($business, $actor, 'workflows.trigger_tested', null, [
            'trigger_event' => $event,
            'executed_count' => $executedCount,
        ], $ip);

        return [
            'dry_run' => false,
            'trigger_event' => $event,
            'executed_count' => $executedCount,
            'logs' => $logs,
            'context' => $sampleContext,
        ];
    }
}
