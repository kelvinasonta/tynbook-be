<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpdateCompanySubscriptionData;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\ModuleManager;

class UpdateCompanySubscriptionAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly ModuleManager $modules,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{company: Business, enabled_modules: list<string>}
     */
    public function execute(User $admin, Business $business, UpdateCompanySubscriptionData $data): array
    {
        $updates = [];
        if ($data->hasPlan && $data->plan !== null) {
            $normalizedPlan = $this->entitlements->normalizePlanId($data->plan);
            $updates['plan'] = $normalizedPlan;
            if ($normalizedPlan !== 'starter' && $business->plan_started_at === null) {
                $updates['plan_started_at'] = now();
            }
        }
        if ($data->hasSubscriptionStatus && $data->subscriptionStatus !== null) {
            $updates['subscription_status'] = $data->subscriptionStatus;
        }
        if ($data->hasPlanRenewsAt) {
            $updates['plan_renews_at'] = $data->planRenewsAt;
        }

        if ($updates !== []) {
            if ($business->owner) {
                $this->entitlements->applyOwnerSubscriptionState($business->owner, $updates, $business);
            } else {
                $business->update($updates);
            }
        }

        $fresh = $business->fresh();

        if ($data->hasEnabledModules && $data->enabledModules !== null) {
            $fresh = $this->modules->updateEnabledModules($fresh, $data->enabledModules);
        }

        $enabledModules = $this->modules->enabledFor($fresh);

        $this->audit->log($fresh, $admin, 'admin.company_subscription_modules_updated', $fresh, [
            'plan' => $fresh->plan,
            'subscription_status' => $fresh->subscription_status,
            'enabled_modules' => $enabledModules,
        ], $data->ipAddress);

        return [
            'company' => $fresh->load('owner:id,name,email')->loadCount('users'),
            'enabled_modules' => $enabledModules,
        ];
    }
}
