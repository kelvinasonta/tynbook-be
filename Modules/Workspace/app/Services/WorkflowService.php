<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Operations\Models\WorkflowLog;
use Modules\Operations\Models\WorkflowRule;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Validation\ValidationException;
use Throwable;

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

        $members = collect();
        if ($business->owner) {
            $members->push([
                'id' => (int) $business->owner->id,
                'name' => $business->owner->name,
                'email' => $business->owner->email,
                'role' => 'owner',
            ]);
        }
        $business->users()
            ->select(['users.id', 'users.name', 'users.email'])
            ->get()
            ->each(function ($user) use ($members): void {
                if (! $members->contains('id', (int) $user->id)) {
                    $members->push([
                        'id' => (int) $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'role' => (string) ($user->pivot->role ?? 'member'),
                    ]);
                }
            });

        return [
            'rules' => $rules,
            'logs' => $logs,
            'supported_triggers' => WorkflowEngineService::SUPPORTED_TRIGGERS,
            'trigger_catalog' => WorkflowEngineService::triggerCatalog(),
            'team_members' => $members->values()->all(),
        ];
    }

    /**
     * Validate rule actions (team membership and webhook URL SSRF safety).
     *
     * @param  list<array<string, mixed>>  $actions
     */
    public function validateActions(Business $business, array $actions): void
    {
        foreach ($actions as $index => $action) {
            if (! empty($action['user_id'])) {
                $this->ensureBusinessMember($business, (int) $action['user_id'], "actions.{$index}.user_id");
            }
            if (! empty($action['assignee_id'])) {
                $this->ensureBusinessMember($business, (int) $action['assignee_id'], "actions.{$index}.assignee_id");
            }
            if (($action['type'] ?? '') === 'send_webhook') {
                $webhookUrl = trim((string) ($action['webhook_url'] ?? ''));
                if ($webhookUrl === '') {
                    throw ValidationException::withMessages([
                        "actions.{$index}.webhook_url" => ['A valid HTTPS/HTTP webhook URL is required.'],
                    ]);
                }
                try {
                    SecurityHelpers::assertSafeOutboundUrl($webhookUrl);
                } catch (Throwable $e) {
                    throw ValidationException::withMessages([
                        "actions.{$index}.webhook_url" => [$e->getMessage()],
                    ]);
                }
            }
        }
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

        $matched = $activeRules->filter(
            fn (WorkflowRule $rule): bool => $this->workflows->matchesConditions($rule->conditions ?? [], $sampleContext)
        )->values();

        return [
            'dry_run' => true,
            'trigger_event' => $event,
            'matched_rules_count' => $matched->count(),
            'matched_rules' => $matched,
            'context' => $sampleContext,
        ];
    }
}
