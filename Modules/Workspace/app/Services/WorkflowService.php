<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\WorkflowLog;
use Modules\Shared\Models\Tenant\WorkflowRule;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Validation\ValidationException;

class WorkflowService
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listRulesAndLogs(Business $business): array
    {
        if (WorkflowRule::count() === 0) {
            $this->workflows->seedDefaults($business);
        }

        $rules = WorkflowRule::orderBy('id')->get();
        $logs = WorkflowLog::with('rule:id,name,trigger_event')
            ->latest('executed_at')
            ->latest('id')
            ->limit(30)
            ->get();

        return [
            'rules' => $rules,
            'logs' => $logs,
            'supported_triggers' => WorkflowEngineService::SUPPORTED_TRIGGERS,
        ];
    }

    public function ensureBusinessMember(Business $business, int $userId, string $field): void
    {
        $isMember = $business->owner_id === $userId
            || $business->users()->where('users.id', $userId)->exists();

        if (! $isMember) {
            throw ValidationException::withMessages([
                $field => ['Selected user does not belong to this organization.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $sampleContext
     * @return array<string, mixed>
     */
    public function dryRunTrigger(string $event, array $sampleContext): array
    {
        $activeRules = WorkflowRule::where('trigger_event', $event)
            ->where('is_active', true)
            ->get();

        $matched = $activeRules->filter(function (WorkflowRule $rule) use ($sampleContext): bool {
            $conditions = $rule->conditions ?? [];
            if (isset($conditions['min_amount_kobo']) && (int) ($sampleContext['amount_kobo'] ?? 0) < (int) $conditions['min_amount_kobo']) {
                return false;
            }
            if (! empty($conditions['category']) && (string) ($sampleContext['category'] ?? '') !== (string) $conditions['category']) {
                return false;
            }
            if (! empty($conditions['stage']) && (string) ($sampleContext['stage'] ?? '') !== (string) $conditions['stage']) {
                return false;
            }

            return true;
        })->values();

        return [
            'dry_run' => true,
            'trigger_event' => $event,
            'matched_rules_count' => $matched->count(),
            'matched_rules' => $matched,
            'context' => $sampleContext,
        ];
    }
}
