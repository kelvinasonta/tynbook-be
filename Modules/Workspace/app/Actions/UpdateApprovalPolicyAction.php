<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\ApprovalPolicy;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PermissionCatalog;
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
            $roleSlugs = $this->normalizeRoleSlugs($stage);
            $requiredPermission = ! empty($stage['required_permission']) ? trim((string) $stage['required_permission']) : null;

            if ($roleSlugs === [] && empty($stage['user_id']) && $requiredPermission === null) {
                abort(422, 'Stage '.($idx + 1).' must assign a role pool, permission capability, or specific approver.');
            }
            if ($requiredPermission !== null && ! PermissionCatalog::isValidKey($requiredPermission)) {
                abort(422, 'Stage '.($idx + 1).' references an unknown permission capability.');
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
            ->map(function (array $s, int $i): array {
                $roleSlugs = $this->normalizeRoleSlugs($s);
                $requiredPermission = ! empty($s['required_permission']) ? trim((string) $s['required_permission']) : null;

                return [
                    'order' => $i + 1,
                    'label' => trim((string) $s['label']),
                    'role_slug' => $roleSlugs[0] ?? null,
                    'role_slugs' => $roleSlugs,
                    'required_permission' => $requiredPermission,
                    'user_id' => ! empty($s['user_id']) ? (int) $s['user_id'] : null,
                ];
            })
            ->all();

        $soloFallback = array_key_exists('solo_fallback_enabled', $validated)
            ? (bool) $validated['solo_fallback_enabled']
            : true;
        $minApprovers = array_key_exists('min_approvers_for_dual_control', $validated)
            ? max(2, min(50, (int) $validated['min_approvers_for_dual_control']))
            : 2;

        $policy = $this->tenancy->runForBusiness($business, function () use ($actionKey, $validated, $normalizedStages, $soloFallback, $minApprovers, $actor): ApprovalPolicy {
            $policy = ApprovalPolicy::where('action_key', $actionKey)->firstOrFail();
            $policy->update([
                'name' => $validated['name'] ?? $policy->name,
                'description' => array_key_exists('description', $validated) ? $validated['description'] : $policy->description,
                'is_active' => (bool) $validated['is_active'],
                'min_amount_kobo' => (int) $validated['min_amount_kobo'],
                'require_maker_checker' => (bool) $validated['require_maker_checker'],
                'solo_fallback_enabled' => $soloFallback,
                'min_approvers_for_dual_control' => $minApprovers,
                'stages' => $normalizedStages,
                'updated_by' => $actor->id,
            ]);

            return $policy->fresh();
        });

        $this->audit->log($business, $actor, 'approval.policy_updated', null, [
            'action_key' => $actionKey,
            'is_active' => $policy->is_active,
            'min_amount_kobo' => $policy->min_amount_kobo,
            'require_maker_checker' => $policy->require_maker_checker,
            'solo_fallback_enabled' => $policy->solo_fallback_enabled,
            'min_approvers_for_dual_control' => $policy->min_approvers_for_dual_control,
            'stages_count' => count($normalizedStages),
        ], $ip);

        return $policy;
    }

    /**
     * @param  array<string, mixed>  $stage
     * @return list<string>
     */
    private function normalizeRoleSlugs(array $stage): array
    {
        $raw = [];
        if (! empty($stage['role_slugs']) && is_array($stage['role_slugs'])) {
            $raw = $stage['role_slugs'];
        } elseif (! empty($stage['role_slug'])) {
            $raw = [$stage['role_slug']];
        }

        return collect($raw)
            ->map(fn ($slug): string => strtolower(trim((string) $slug)))
            ->filter(fn (string $slug): bool => $slug !== '')
            ->unique()
            ->values()
            ->all();
    }
}
