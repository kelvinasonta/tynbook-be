<?php

namespace Modules\Subscription\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Modules\Auth\Models\User;
use Modules\Subscription\Models\PlatformPlan;
use Modules\Workspace\Models\Business;

class EntitlementService
{
    public const PLANS_CACHE_KEY = 'platform:plans:v1';
    public const PLANS = [
        'starter' => [
            'id' => 'starter',
            'name' => 'Starter',
            'price_kobo' => 0,
            'annual_price_kobo' => 0,
            'interval' => 'monthly',
            'monthly_invoices_limit' => 100,
            'customers_limit' => 50,
            'team_members_limit' => 1,
            'workspaces_limit' => 1,
            'vault_storage_limit_bytes' => 1_073_741_824, // 1 GB
            'auto_chasers' => true,
            'custom_chaser_rules' => false,
            'whatsapp_sms_chasers' => false,
            'recurring_invoices' => false,
            'csv_export' => false,
            'csv_import' => true,
            'paystack_webhook' => false,
            'multi_org' => false,
            'queued_exports' => false,
            'approvals' => false,
            'description' => 'For solo founders & micro-businesses getting paid faster.',
        ],
        'business' => [
            'id' => 'business',
            'name' => 'Business',
            'price_kobo' => 1_500_000, // ₦15,000/mo
            'annual_price_kobo' => 15_000_000,
            'interval' => 'monthly',
            'monthly_invoices_limit' => 500,
            'customers_limit' => null,
            'team_members_limit' => 5,
            'workspaces_limit' => 1,
            'vault_storage_limit_bytes' => 10_737_418_240, // 10 GB
            'auto_chasers' => true,
            'custom_chaser_rules' => true,
            'whatsapp_sms_chasers' => true,
            'recurring_invoices' => true,
            'csv_export' => true,
            'csv_import' => true,
            'paystack_webhook' => true,
            'multi_org' => false,
            'queued_exports' => false,
            'approvals' => true,
            'description' => 'For growing SMEs with a finance desk, CRM, projects & recurring clients.',
        ],
        'enterprise' => [
            'id' => 'enterprise',
            'name' => 'Enterprise',
            'price_kobo' => 4_500_000, // ₦45,000/mo
            'annual_price_kobo' => 45_000_000,
            'interval' => 'monthly',
            'monthly_invoices_limit' => null,
            'customers_limit' => null,
            'team_members_limit' => null,
            'workspaces_limit' => 5,
            'vault_storage_limit_bytes' => 53_687_091_200, // 50 GB
            'auto_chasers' => true,
            'custom_chaser_rules' => true,
            'whatsapp_sms_chasers' => true,
            'recurring_invoices' => true,
            'csv_export' => true,
            'csv_import' => true,
            'paystack_webhook' => true,
            'multi_org' => true,
            'queued_exports' => true,
            'approvals' => true,
            'description' => 'For high-volume distributors, multi-branch teams & enterprise ops.',
        ],
    ];

    /**
     * Load configured billing plans from config/billing.php merged with live
     * Super Admin overrides from `platform_plans` (Redis-cached).
     *
     * @return array<string, array<string, mixed>>
     */
    public function plans(): array
    {
        $base = $this->baseConfigPlans();
        $dbPlans = $this->loadPlatformPlanOverrides();

        if ($dbPlans === []) {
            return $base;
        }

        $merged = $base;
        foreach ($dbPlans as $planKey => $override) {
            $fallback = $merged[$planKey] ?? [
                'id' => $planKey,
                'name' => ucfirst($planKey),
                'price_kobo' => 0,
                'annual_price_kobo' => 0,
                'interval' => 'monthly',
                'monthly_invoices_limit' => null,
                'customers_limit' => null,
                'team_members_limit' => null,
                'workspaces_limit' => 1,
                'vault_storage_limit_bytes' => 1_073_741_824,
                'auto_chasers' => true,
                'custom_chaser_rules' => false,
                'whatsapp_sms_chasers' => false,
                'recurring_invoices' => false,
                'csv_export' => false,
                'csv_import' => true,
                'paystack_webhook' => false,
                'multi_org' => false,
                'queued_exports' => false,
                'approvals' => false,
                'features_map' => [],
                'features' => [],
                'description' => '',
            ];

            $basePriceKobo = (int) ($fallback['price_kobo'] ?? 0);
            $newPriceKobo = (int) ($override['price_kobo'] ?? $basePriceKobo);
            $annualPriceKobo = $newPriceKobo !== $basePriceKobo
                ? $newPriceKobo * 10
                : (int) ($fallback['annual_price_kobo'] ?? ($newPriceKobo * 10));

            $merged[$planKey] = array_merge($fallback, [
                'id' => $planKey,
                'plan_key' => $planKey,
                'name' => (string) ($override['name'] ?? $fallback['name']),
                'price_kobo' => $newPriceKobo,
                'annual_price_kobo' => $annualPriceKobo,
                'monthly_invoices_limit' => $override['monthly_invoices_limit'],
                'team_members_limit' => $override['team_members_limit'],
                'is_active' => (bool) ($override['is_active'] ?? true),
                'features' => (is_array($override['features'] ?? null) && $override['features'] !== [])
                    ? array_values($override['features'])
                    : ($fallback['features'] ?? []),
            ]);

            if (is_array($override['modules'] ?? null) && $override['modules'] !== []) {
                $merged[$planKey]['modules'] = array_values($override['modules']);
            }
        }

        return $merged;
    }

    /**
     * Publicly visible active plans ordered by monthly price ascending.
     *
     * @return list<array<string, mixed>>
     */
    public function publicPlans(): array
    {
        $active = [];
        foreach ($this->plans() as $planKey => $plan) {
            if (($plan['is_active'] ?? true) === false) {
                continue;
            }
            $plan['id'] = (string) ($plan['id'] ?? $planKey);
            $plan['plan_key'] = (string) ($plan['plan_key'] ?? $planKey);
            $plan['is_popular'] = $plan['plan_key'] === 'business';
            $active[] = $plan;
        }

        usort($active, static fn (array $a, array $b): int => ((int) ($a['price_kobo'] ?? 0)) <=> ((int) ($b['price_kobo'] ?? 0)));

        return array_values($active);
    }

    public function forgetPlansCache(): void
    {
        Cache::forget(self::PLANS_CACHE_KEY);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function baseConfigPlans(): array
    {
        $configured = config('billing.plans');
        if (! is_array($configured) || $configured === []) {
            return self::PLANS;
        }

        $merged = [];
        foreach ($configured as $id => $plan) {
            if (! is_array($plan)) {
                continue;
            }
            $fallback = self::PLANS[$id] ?? [];
            $merged[$id] = array_merge($fallback, $plan, ['is_active' => true]);
        }

        return $merged !== [] ? $merged : self::PLANS;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadPlatformPlanOverrides(): array
    {
        try {
            return Cache::remember(self::PLANS_CACHE_KEY, 300, static function (): array {
                if (! Schema::hasTable('platform_plans')) {
                    return [];
                }

                $rows = PlatformPlan::query()->orderBy('price_kobo')->get();
                $map = [];
                foreach ($rows as $row) {
                    $key = (string) $row->plan_key;
                    if ($key === '') {
                        continue;
                    }
                    $map[$key] = [
                        'name' => $row->name,
                        'price_kobo' => (int) $row->price_kobo,
                        'monthly_invoices_limit' => $row->monthly_invoices_limit !== null ? (int) $row->monthly_invoices_limit : null,
                        'team_members_limit' => $row->team_members_limit !== null ? (int) $row->team_members_limit : null,
                        'modules' => is_array($row->modules) ? $row->modules : null,
                        'features' => is_array($row->features) ? $row->features : null,
                        'is_active' => (bool) $row->is_active,
                    ];
                }

                return $map;
            });
        } catch (\Throwable) {
            return [];
        }
    }

    public function normalizePlanId(string $planId): string
    {
        return match ($planId) {
            'growth' => 'business',
            'scale' => 'enterprise',
            default => $planId,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPlan(string $planId): ?array
    {
        $plans = $this->plans();

        return $plans[$this->normalizePlanId($planId)] ?? null;
    }

    public function isOnActiveTrial(Business $business): bool
    {
        $owner = $business->owner;
        $businessStatus = $business->subscription_status ?? 'active';
        $ownerStatus = $owner?->subscription_status ?? 'active';
        $trialEndsAt = $business->trial_ends_at;

        if ($trialEndsAt !== null) {
            return now()->lte($trialEndsAt)
                && ! in_array($businessStatus, ['expired', 'inactive'], true);
        }

        return $businessStatus === 'trialing' || $ownerStatus === 'trialing';
    }

    /**
     * Resolve the effective active plan ID, accounting for active trials, expired grace periods, and cancelled renewals.
     */
    public function resolveEffectivePlanId(Business $business): string
    {
        $owner = $business->owner;
        $rawPlanId = ($owner?->plan ?: $business->plan) ?: 'starter';
        $planId = $this->normalizePlanId($rawPlanId);
        $plans = $this->plans();

        if (! isset($plans[$planId])) {
            return 'starter';
        }

        $isActiveTrial = $this->isOnActiveTrial($business);

        if ($planId === 'starter') {
            return $isActiveTrial ? 'business' : 'starter';
        }

        $status = ($owner?->subscription_status ?? $business->subscription_status) ?? 'active';
        $graceEndsAt = $owner?->grace_ends_at ?? $business->grace_ends_at;
        $renewsAt = $owner?->plan_renews_at ?? $business->plan_renews_at;
        $rawPending = $owner?->pending_downgrade_plan ?? $business->pending_downgrade_plan;
        $pendingDowngrade = $rawPending !== null ? $this->normalizePlanId($rawPending) : null;

        if (($status === 'trialing' || $business->subscription_status === 'trialing') && ! $isActiveTrial) {
            return 'starter';
        }

        if ($status === 'grace_period' && $graceEndsAt !== null && now()->gt($graceEndsAt)) {
            return 'starter';
        }

        if ($pendingDowngrade !== null && isset($plans[$pendingDowngrade]) && $renewsAt !== null && now()->gt($renewsAt)) {
            return $pendingDowngrade;
        }

        if ($status === 'cancelled' && $renewsAt !== null && now()->gt($renewsAt)) {
            return 'starter';
        }

        if (in_array($status, ['expired', 'inactive'], true)) {
            return 'starter';
        }

        return $planId;
    }

    /**
     * Apply owner-level subscription state to the owner and propagate to all owned workspaces,
     * enforcing Enterprise multi-org workspace locking/unlocking in one place.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function applyOwnerSubscriptionState(User $owner, array $attributes, ?Business $primaryBusiness = null): void
    {
        $ownerColumns = [
            'plan',
            'subscription_status',
            'plan_renews_at',
            'grace_ends_at',
            'cancelled_at',
            'pending_downgrade_plan',
            'paystack_customer_code',
            'paystack_subscription_code',
            'paystack_email_token',
        ];
        $businessOnlyColumns = [
            'plan_started_at',
            'failed_payment_attempts',
        ];

        $normalized = $attributes;
        if (array_key_exists('plan', $normalized) && $normalized['plan'] !== null) {
            $normalized['plan'] = $this->normalizePlanId((string) $normalized['plan']);
        }
        if (array_key_exists('pending_downgrade_plan', $normalized) && $normalized['pending_downgrade_plan'] !== null) {
            $normalized['pending_downgrade_plan'] = $this->normalizePlanId((string) $normalized['pending_downgrade_plan']);
        }

        $ownerUpdates = array_intersect_key($normalized, array_flip($ownerColumns));
        if ($ownerUpdates !== []) {
            $owner->forceFill($ownerUpdates)->save();
        }

        $effectivePlan = $this->normalizePlanId((string) ($owner->plan ?: 'starter'));
        $owned = Business::where('owner_id', $owner->id)->orderBy('id')->get();
        if ($owned->isEmpty()) {
            return;
        }

        $sharedBusinessUpdates = array_intersect_key(
            $normalized,
            array_flip(array_merge($ownerColumns, $businessOnlyColumns))
        );
        $sharedBusinessUpdates['plan'] = $effectivePlan;

        if ($effectivePlan === 'enterprise') {
            foreach ($owned as $biz) {
                $updates = $sharedBusinessUpdates;
                if ($biz->status === 'plan_locked') {
                    $updates['status'] = 'active';
                }
                $biz->forceFill($updates)->save();
            }

            return;
        }

        $primaryId = $primaryBusiness?->id ?? $owner->active_business_id;
        $primary = $owned->firstWhere('id', $primaryId) ?? $owned->first();

        foreach ($owned as $biz) {
            $updates = $sharedBusinessUpdates;
            if ($primary && $biz->id === $primary->id) {
                if ($biz->status === 'plan_locked') {
                    $updates['status'] = 'active';
                }
            } elseif ($biz->status === 'active') {
                $updates['status'] = 'plan_locked';
            }
            $biz->forceFill($updates)->save();
        }
    }

    /**
     * Sync the owner's active plan across all owned workspaces and lock extra workspaces
     * whenever the owner is not on Enterprise.
     */
    public function syncOwnerWorkspaces(User $owner, string $effectivePlanId): void
    {
        $this->applyOwnerSubscriptionState($owner, ['plan' => $effectivePlanId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function planFor(Business $business): array
    {
        $plans = $this->plans();
        $effectiveId = $this->resolveEffectivePlanId($business);

        return $plans[$effectiveId] ?? $plans['starter'] ?? self::PLANS['starter'];
    }

    public function canCreateInvoice(Business $business): bool
    {
        $limit = $this->planFor($business)['monthly_invoices_limit'] ?? null;
        if ($limit === null) {
            return true;
        }

        $countThisMonth = $business->invoices()
            ->where(fn ($q) => $q->whereNull('document_type')->orWhere('document_type', 'invoice'))
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        return $countThisMonth < $limit;
    }

    public function canCreateCustomer(Business $business): bool
    {
        $limit = $this->planFor($business)['customers_limit'] ?? null;
        if ($limit === null) {
            return true;
        }

        return $business->customers()->count() < $limit;
    }

    public function workspacesLimitFor(Business $business): ?int
    {
        $limit = $this->planFor($business)['workspaces_limit'] ?? null;
        if ($limit === null) {
            return null;
        }

        return (int) $limit > 0 ? (int) $limit : null;
    }

    public function canCreateWorkspace(User $owner, ?Business $activeBusiness = null): bool
    {
        $ownedBusiness = ($activeBusiness && (int) $activeBusiness->owner_id === (int) $owner->id)
            ? $activeBusiness
            : $owner->ownedBusinesses()->first();

        $ownedCount = $owner->ownedBusinesses()->count();
        if ($ownedCount === 0 || ! $ownedBusiness) {
            return true;
        }

        if ($ownedCount >= 1 && ! $this->canUseFeature($ownedBusiness, 'multi_org')) {
            return false;
        }

        $limit = $this->workspacesLimitFor($ownedBusiness);
        if ($limit === null) {
            return true;
        }

        return $ownedCount < $limit;
    }

    public function canUseFeature(Business $business, string $feature): bool
    {
        $plan = $this->planFor($business);
        if (array_key_exists($feature, $plan)) {
            return (bool) $plan[$feature];
        }

        $featuresMap = $plan['features_map'] ?? [];

        return (bool) ($featuresMap[$feature] ?? false);
    }

    public function canInviteMember(Business $business): bool
    {
        $limit = $this->planFor($business)['team_members_limit'] ?? null;
        if ($limit === null) {
            return true;
        }

        $activeMembers = $business->users()->count();
        $pendingInvites = $business->invitations()
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->count();

        return ($activeMembers + $pendingInvites) < $limit;
    }

    public function canUseRecurringInvoices(Business $business): bool
    {
        return (bool) ($this->planFor($business)['recurring_invoices'] ?? false);
    }

    public function vaultStorageLimitBytesFor(Business $business): int
    {
        $limit = $this->planFor($business)['vault_storage_limit_bytes'] ?? 1_073_741_824;

        return max(0, (int) $limit);
    }

    public function canUploadDocument(Business $business, int $usedBytes, int $incomingBytes): bool
    {
        $limit = $this->vaultStorageLimitBytesFor($business);

        return ($usedBytes + $incomingBytes) <= $limit;
    }

    public function canExportCsv(Business $business): bool
    {
        return (bool) ($this->planFor($business)['csv_export'] ?? false);
    }

    public function canCreateCustomChaserRules(Business $business): bool
    {
        return (bool) ($this->planFor($business)['custom_chaser_rules'] ?? false);
    }

    public function canUseWhatsappSmsChasers(Business $business): bool
    {
        return (bool) ($this->planFor($business)['whatsapp_sms_chasers'] ?? false);
    }

    public function canUseApprovals(Business $business): bool
    {
        return $this->canUseFeature($business, 'approvals');
    }

    /**
     * @return array<string, mixed>
     */
    public function usageSummary(Business $business): array
    {
        $owner = $business->owner;
        $plan = $this->planFor($business);
        $subscriptionStatus = ($owner?->subscription_status ?? $business->subscription_status) ?? 'active';
        $graceEndsAt = $owner?->grace_ends_at ?? $business->grace_ends_at;
        $planRenewsAt = $owner?->plan_renews_at ?? $business->plan_renews_at;
        $cancelledAt = $owner?->cancelled_at ?? $business->cancelled_at;
        $pendingDowngrade = $owner?->pending_downgrade_plan ?? $business->pending_downgrade_plan;
        $subCode = $owner?->paystack_subscription_code ?? $business->paystack_subscription_code;
        $inGracePeriod = $subscriptionStatus === 'grace_period'
            && ($graceEndsAt === null || now()->lte($graceEndsAt));

        return [
            'plan' => $plan,
            'subscription_status' => $subscriptionStatus,
            'is_on_trial' => $this->isOnActiveTrial($business),
            'trial_ends_at' => $business->trial_ends_at?->toIso8601String(),
            'in_grace_period' => $inGracePeriod,
            'grace_ends_at' => $graceEndsAt?->toIso8601String(),
            'plan_started_at' => $business->plan_started_at?->toIso8601String(),
            'plan_renews_at' => $planRenewsAt?->toIso8601String(),
            'cancelled_at' => $cancelledAt?->toIso8601String(),
            'pending_downgrade_plan' => $pendingDowngrade !== null ? $this->normalizePlanId($pendingDowngrade) : null,
            'failed_payment_attempts' => (int) ($business->failed_payment_attempts ?? 0),
            'has_paystack_subscription' => ! empty($subCode),
            'paystack_subscription_code' => $this->maskSubscriptionCode($subCode),
            'invoices_this_month' => $business->invoices()
                ->where(fn ($q) => $q->whereNull('document_type')->orWhere('document_type', 'invoice'))
                ->where('created_at', '>=', now()->startOfMonth())
                ->count(),
            'customers_count' => $business->customers()->count(),
            'team_members_count' => $business->users()->count(),
            'workspaces_count' => $owner ? $owner->ownedBusinesses()->count() : 1,
        ];
    }

    private function maskSubscriptionCode(?string $code): ?string
    {
        $trimmed = trim((string) $code);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) <= 8) {
            return str_repeat('*', strlen($trimmed));
        }

        return substr($trimmed, 0, 4).'****'.substr($trimmed, -4);
    }
}
