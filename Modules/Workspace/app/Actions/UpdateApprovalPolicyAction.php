<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalPolicy;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class UpdateApprovalPolicyAction
{
    public function __construct(
        private readonly ApprovalWorkflowService $workflows,
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, string $actionKey, array $validated, ?string $ip): ApprovalPolicy
    {
        $validKeys = array_column(ApprovalWorkflowService::actionCatalog(), 'action_key');
        abort_unless(in_array($actionKey, $validKeys, true), 404, 'Unknown approval action.');

        foreach ($validated['stages'] as $idx => $stage) {
            if (empty($stage['role_slug']) && empty($stage['user_id'])) {
                abort(422, 'Stage '.($idx + 1).' must assign either a role or a specific approver.');
            }
            if (! empty($stage['user_id'])) {
                $exists = $business->users()
                    ->where('users.id', (int) $stage['user_id'])
                    ->wherePivot('status', 'active')
                    ->exists();
                if (! $exists && (int) $business->owner_id !== (int) $stage['user_id']) {
                    abort(422, 'Selected stage user is not an active member of this organization.');
                }
            }
        }

        $this->workflows->seedDefaultPolicies($business);

        $normalizedStages = collect($validated['stages'])
            ->values()
            ->map(fn (array $s, int $i): array => [
                'order' => $i + 1,
                'label' => trim((string) $s['label']),
                'role_slug' => ! empty($s['role_slug']) ? strtolower(trim((string) $s['role_slug'])) : null,
                'user_id' => ! empty($s['user_id']) ? (int) $s['user_id'] : null,
            ])
            ->all();

        $policy = $this->tenancy->runForBusiness($business, function () use ($actionKey, $validated, $normalizedStages, $actor): ApprovalPolicy {
            $policy = ApprovalPolicy::where('action_key', $actionKey)->firstOrFail();
            $policy->update([
                'name' => $validated['name'] ?? $policy->name,
                'description' => array_key_exists('description', $validated) ? $validated['description'] : $policy->description,
                'is_active' => (bool) $validated['is_active'],
                'min_amount_kobo' => (int) $validated['min_amount_kobo'],
                'require_maker_checker' => (bool) $validated['require_maker_checker'],
                'stages' => $normalizedStages,
                'updated_by' => $actor->id,
            ]);

            return $policy->fresh();
        });

        $this->audit->log($business, $actor, 'approval.policy_updated', null, [
            'action_key' => $actionKey,
            'is_active' => $policy->is_active,
            'min_amount_kobo' => $policy->min_amount_kobo,
            'stages_count' => count($normalizedStages),
        ], $ip);

        return $policy;
    }
}
