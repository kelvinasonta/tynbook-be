<?php

namespace App\Services\Admin;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Models\TenantBackup;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\ModuleManager;

class AdminCompanyService
{
    private const PLAN_MRR_NGN = [
        'starter' => 0,
        'growth' => 15000,
        'business' => 45000,
    ];

    public function __construct(
        private readonly ModuleManager $modules,
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    public function paginateCompanies(
        string $search,
        string $status,
        string $plan,
        string $industry,
        int $perPage,
    ): LengthAwarePaginator {
        return Business::query()
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($plan !== '' && $plan !== 'all', fn ($q) => $q->where('plan', $plan))
            ->when($industry !== '', function ($q) use ($industry): void {
                $escapedIndustry = SecurityHelpers::escapeLike($industry);
                $q->where('industry', 'like', "%{$escapedIndustry}%");
            })
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('name', 'like', "%{$escaped}%")
                        ->orWhere('slug', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%")
                        ->orWhere('rc_number', 'like', "%{$escaped}%")
                        ->orWhere('tin', 'like', "%{$escaped}%")
                        ->orWhere('tenant_schema', 'like', "%{$escaped}%")
                        ->orWhereHas('owner', function ($oq) use ($escaped): void {
                            $oq->where('name', 'like', "%{$escaped}%")
                                ->orWhere('email', 'like', "%{$escaped}%");
                        });
                });
            })
            ->with('owner:id,name,email,is_suspended')
            ->withCount(['users', 'invoices', 'payments'])
            ->latest('id')
            ->paginate(min(100, max(1, $perPage)))
            ->through(function (Business $company): array {
                $mrrNgn = $this->mrrContributionNgn($company);

                return [
                    ...$company->toArray(),
                    'enabled_modules' => $this->modules->enabledFor($company),
                    'mrr_contribution_ngn' => $mrrNgn,
                    'mrr_contribution_kobo' => $mrrNgn * 100,
                ];
            });
    }

    /**
     * @return array<string, mixed>
     */
    public function showDetail(Business $business): array
    {
        $business->load([
            'owner:id,name,email,is_suspended,last_login_at',
            'users:id,name,email,is_suspended,last_login_at',
        ])->loadCount(['users', 'invoices', 'payments', 'customers']);

        $isProvisioned = $business->tenant_provisioned_at !== null;
        $tables = $isProvisioned ? $this->tenancy->listTables($business) : [];
        $indexes = $isProvisioned ? $this->tenancy->listIndexes($business) : [];

        $backups = TenantBackup::where('business_id', $business->id)
            ->with('creator:id,name,email')
            ->latest('id')
            ->limit(25)
            ->get();

        $subscriptionPayments = SubscriptionPayment::where('business_id', $business->id)
            ->with('user:id,name,email')
            ->latest('id')
            ->limit(20)
            ->get();

        $recentAuditLogs = AuditLog::where('business_id', $business->id)
            ->with('user:id,name,email')
            ->latest('id')
            ->limit(20)
            ->get();

        $auditTotal = AuditLog::where('business_id', $business->id)->count();

        return [
            'company' => [
                ...$business->toArray(),
                'enabled_modules' => $this->modules->enabledFor($business),
                'mrr_contribution_ngn' => $this->mrrContributionNgn($business),
            ],
            'tenancy' => [
                'driver' => $this->tenancy->defaultDriver(),
                'schema' => $business->tenant_schema ?? $this->tenancy->schemaName($business),
                'provisioned_at' => $business->tenant_provisioned_at?->toIso8601String(),
                'tables' => $tables,
                'indexes' => $indexes,
                'tables_count' => count($tables),
                'indexes_count' => count($indexes),
            ],
            'backups' => $backups,
            'subscription_payments' => $subscriptionPayments,
            'audit_summary' => [
                'total_events' => $auditTotal,
                'recent_logs' => $recentAuditLogs,
            ],
            'module_catalog' => $this->modules->catalog(),
        ];
    }

    public function mrrContributionNgn(Business $company): int
    {
        if ($company->status !== 'active') {
            return 0;
        }

        if (in_array($company->subscription_status, ['expired', 'inactive'], true)) {
            return 0;
        }

        return self::PLAN_MRR_NGN[$company->plan ?? 'starter'] ?? 0;
    }
}
