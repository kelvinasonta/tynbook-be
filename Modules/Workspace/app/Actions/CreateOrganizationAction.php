<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\ChaserService;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;

class CreateOrganizationAction
{
    public function __construct(
        private readonly ChaserService $chasers,
        private readonly RoleService $roleService,
        private readonly TenantDatabaseManager $tenancy,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(User $user, array $validated, ?string $ip): Business
    {
        $business = DB::transaction(function () use ($user, $validated): Business {
            /** @var User $freshUser */
            $freshUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $ownedCount = $freshUser->ownedBusinesses()->count();
            $sourceBusiness = $freshUser->ownedBusinesses()->first();

            if ($ownedCount >= 1 && $sourceBusiness) {
                if (! $this->entitlements->canUseFeature($sourceBusiness, 'multi_org')) {
                    abort(402, 'Multi-organization workspaces are available on the Enterprise plan.');
                }

                $limit = $this->entitlements->workspacesLimitFor($sourceBusiness);
                if ($limit !== null && $ownedCount >= $limit) {
                    abort(402, "Your Enterprise plan includes up to {$limit} workspaces. Contact our onboarding team to add more entities.");
                }
            }

            $userPlan = $this->entitlements->normalizePlanId((string) ($freshUser->plan ?: 'starter'));
            $sourcePlan = $sourceBusiness ? $this->entitlements->resolveEffectivePlanId($sourceBusiness) : 'starter';
            $effectivePlan = $userPlan !== 'starter' ? $userPlan : $sourcePlan;
            $subscriptionStatus = ($freshUser->subscription_status ?? $sourceBusiness?->subscription_status) ?: 'active';
            $planRenewsAt = $freshUser->plan_renews_at ?? $sourceBusiness?->plan_renews_at;
            $graceEndsAt = $freshUser->grace_ends_at ?? $sourceBusiness?->grace_ends_at;
            $cancelledAt = $freshUser->cancelled_at ?? $sourceBusiness?->cancelled_at;
            $pendingDowngrade = $freshUser->pending_downgrade_plan ?? $sourceBusiness?->pending_downgrade_plan;

            $business = Business::create([
                'owner_id' => $freshUser->id,
                'name' => $validated['name'],
                'slug' => Business::generateUniqueSlug($validated['name']),
                'plan' => $effectivePlan,
                'subscription_status' => $subscriptionStatus,
                'plan_started_at' => $effectivePlan !== 'starter' ? ($sourceBusiness?->plan_started_at ?? now()) : null,
                'plan_renews_at' => $planRenewsAt,
                'grace_ends_at' => $graceEndsAt,
                'cancelled_at' => $cancelledAt,
                'pending_downgrade_plan' => $pendingDowngrade !== null ? $this->entitlements->normalizePlanId($pendingDowngrade) : null,
                'paystack_customer_code' => $freshUser->paystack_customer_code ?? $sourceBusiness?->paystack_customer_code,
                'paystack_subscription_code' => $freshUser->paystack_subscription_code ?? $sourceBusiness?->paystack_subscription_code,
                'paystack_email_token' => $freshUser->paystack_email_token ?? $sourceBusiness?->paystack_email_token,
                'rc_number' => $validated['rc_number'] ?? null,
                'tin' => $validated['tin'] ?? null,
                'email' => $validated['email'] ?? $freshUser->email,
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'account_name' => $validated['account_name'] ?? $validated['name'],
                'paystack_payment_link' => $validated['paystack_payment_link'] ?? null,
                'default_vat_rate' => $validated['default_vat_rate'] ?? 7.50,
                'default_wht_rate' => $validated['default_wht_rate'] ?? 0.00,
                'invoice_prefix' => $validated['invoice_prefix'] ?? 'INV',
                'currency' => $validated['currency'] ?? 'NGN',
                'credit_limit_mode' => $validated['credit_limit_mode'] ?? 'block',
                'brand_color' => $validated['brand_color'] ?? '#1B212D',
                'accent_color' => $validated['accent_color'] ?? '#C8EE44',
                'tagline' => $validated['tagline'] ?? null,
                'website' => $validated['website'] ?? null,
            ]);

            $this->roleService->ensureDefaultRoles($business);
            $ownerRole = $this->roleService->resolveRole($business, 'owner');

            $business->users()->attach($freshUser->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);
            $this->chasers->seedDefaultRules($business);
            $freshUser->forceFill(['active_business_id' => $business->id])->save();

            return $business;
        });

        $fresh = $this->tenancy->provision($business->fresh());

        $this->audit->log($fresh, $user, 'organization.created', $fresh, [
            'name' => $fresh->name,
            'slug' => $fresh->slug,
            'tenant_schema' => $fresh->tenant_schema,
        ], $ip);

        return $fresh;
    }
}
