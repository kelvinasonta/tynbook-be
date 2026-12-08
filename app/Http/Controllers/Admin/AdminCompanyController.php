<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Shared\Models\TenantBackup;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\ChaserService;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminCompanyController extends Controller
{
    private const PLAN_MRR_NGN = [
        'starter' => 0,
        'growth' => 15000,
        'business' => 45000,
    ];

    public function index(Request $request, ModuleManager $modules): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $plan = trim((string) $request->query('plan', ''));
        $industry = trim((string) $request->query('industry', ''));
        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));

        $paginator = Business::query()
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
            ->paginate($perPage)
            ->through(function (Business $company) use ($modules): array {
                $mrrNgn = $this->mrrContributionNgn($company);

                return [
                    ...$company->toArray(),
                    'enabled_modules' => $modules->enabledFor($company),
                    'mrr_contribution_ngn' => $mrrNgn,
                    'mrr_contribution_kobo' => $mrrNgn * 100,
                ];
            });

        return response()->json([
            'companies' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(
        Request $request,
        RoleService $roleService,
        ChaserService $chasers,
        TenantDatabaseManager $tenancy,
        ModuleManager $modules,
        AuditLogger $audit
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'industry' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:500'],
            'rc_number' => ['nullable', 'string', 'max:64'],
            'tin' => ['nullable', 'string', 'max:64'],
            'plan' => ['nullable', 'in:starter,growth,business'],
            'subscription_status' => ['nullable', 'in:active,trialing,grace_period,cancelled,expired,inactive'],
            'enabled_modules' => ['nullable', 'array'],
            'enabled_modules.*' => ['string', 'max:40'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'owner_email' => ['required_without:owner_id', 'nullable', 'email', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'owner_password' => ['nullable', 'string', 'min:8'],
        ]);

        [$business, $ownerCreated] = DB::transaction(function () use ($validated, $roleService, $chasers): array {
            $ownerCreated = false;
            if (! empty($validated['owner_id'])) {
                $owner = User::findOrFail((int) $validated['owner_id']);
            } else {
                $ownerEmail = strtolower(trim((string) $validated['owner_email']));
                $owner = User::whereRaw('LOWER(email) = ?', [$ownerEmail])->first();

                if (! $owner) {
                    $owner = User::create([
                        'name' => trim((string) ($validated['owner_name'] ?? '')) ?: Str::before($ownerEmail, '@'),
                        'email' => $ownerEmail,
                        'password' => $validated['owner_password'] ?? Str::random(24),
                    ]);
                    $ownerCreated = true;
                }
            }

            $plan = $validated['plan'] ?? 'starter';

            $business = Business::create([
                'owner_id' => $owner->id,
                'name' => $validated['name'],
                'slug' => Business::generateUniqueSlug($validated['name']),
                'industry' => $validated['industry'] ?? null,
                'email' => $validated['email'] ?? $owner->email,
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'rc_number' => $validated['rc_number'] ?? null,
                'tin' => $validated['tin'] ?? null,
                'plan' => $plan,
                'subscription_status' => $validated['subscription_status'] ?? 'active',
                'plan_started_at' => $plan !== 'starter' ? now() : null,
                'status' => 'active',
                'default_vat_rate' => 7.50,
                'default_wht_rate' => 0.00,
                'invoice_prefix' => 'INV',
                'brand_color' => '#1B212D',
                'accent_color' => '#C8EE44',
            ]);

            $roleService->ensureDefaultRoles($business);
            $ownerRole = $roleService->resolveRole($business, 'owner');

            $business->users()->attach($owner->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);

            if ($owner->active_business_id === null) {
                $owner->forceFill(['active_business_id' => $business->id])->save();
            }

            $chasers->seedDefaultRules($business);

            return [$business, $ownerCreated];
        });

        $fresh = $tenancy->provision($business->fresh());

        if (array_key_exists('enabled_modules', $validated) && is_array($validated['enabled_modules'])) {
            $fresh = $modules->updateEnabledModules($fresh, $validated['enabled_modules']);
        }

        $audit->log($fresh, $admin, 'admin.company_created', $fresh, [
            'name' => $fresh->name,
            'plan' => $fresh->plan,
            'tenant_schema' => $fresh->tenant_schema,
            'owner_created' => $ownerCreated,
        ], $request->ip());

        $fresh->load('owner:id,name,email,is_suspended')->loadCount(['users', 'invoices', 'payments']);

        return response()->json([
            'company' => [
                ...$fresh->toArray(),
                'enabled_modules' => $modules->enabledFor($fresh),
                'mrr_contribution_ngn' => $this->mrrContributionNgn($fresh),
            ],
            'owner_created' => $ownerCreated,
        ], 201);
    }

    public function show(
        Request $request,
        Business $business,
        TenantDatabaseManager $tenancy,
        ModuleManager $modules
    ): JsonResponse {
        $this->assertSuperAdmin($request);

        $business->load([
            'owner:id,name,email,is_suspended,last_login_at',
            'users:id,name,email,is_suspended,last_login_at',
        ])->loadCount(['users', 'invoices', 'payments', 'customers']);

        $isProvisioned = $business->tenant_provisioned_at !== null;
        $tables = $isProvisioned ? $tenancy->listTables($business) : [];
        $indexes = $isProvisioned ? $tenancy->listIndexes($business) : [];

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

        return response()->json([
            'company' => [
                ...$business->toArray(),
                'enabled_modules' => $modules->enabledFor($business),
                'mrr_contribution_ngn' => $this->mrrContributionNgn($business),
            ],
            'tenancy' => [
                'driver' => $tenancy->defaultDriver(),
                'schema' => $business->tenant_schema ?? $tenancy->schemaName($business),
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
            'module_catalog' => $modules->catalog(),
        ]);
    }

    public function updateStatus(Request $request, Business $business, AuditLogger $audit): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'status' => ['required', 'in:active,suspended,archived'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $previous = $business->status;
        $business->update(['status' => $validated['status']]);
        $fresh = $business->fresh()->load('owner:id,name,email')->loadCount('users');

        $audit->log($fresh, $admin, 'admin.company_status_updated', $fresh, [
            'from' => $previous,
            'to' => $validated['status'],
            'reason' => $validated['reason'] ?? null,
        ], $request->ip());

        return response()->json([
            'company' => $fresh,
        ]);
    }

    public function destroy(
        Request $request,
        Business $business,
        TenantDatabaseManager $tenancy,
        AuditLogger $audit
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        $shouldHardDelete = $business->status === 'suspended'
            || $request->boolean('force')
            || $request->boolean('permanent');

        $tenancy->dropTenantSchema($business);

        if ($shouldHardDelete) {
            DB::transaction(function () use ($business): void {
                User::where('active_business_id', $business->id)->update(['active_business_id' => null]);

                $business->payments()->delete();
                $business->receipts()->delete();
                $business->invoices()->delete();
                $business->recurringInvoices()->delete();
                $business->customers()->forceDelete();
                $business->forceDelete();
            });

            return response()->json([
                'deleted' => true,
                'mode' => 'deleted',
                'message' => 'Company and isolated tenant schema permanently deleted.',
            ]);
        }

        $business->update([
            'status' => 'archived',
            'tenant_schema' => null,
        ]);

        $fresh = $business->fresh();

        $audit->log($fresh, $admin, 'admin.company_archived', $fresh, [
            'name' => $fresh->name,
        ], $request->ip());

        return response()->json([
            'deleted' => true,
            'mode' => 'archived',
            'company' => $fresh,
            'message' => 'Company archived and tenant schema dropped.',
        ]);
    }

    public function updateSubscriptionAndModules(
        Request $request,
        Business $business,
        ModuleManager $modules,
        AuditLogger $audit
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'plan' => ['sometimes', 'required', 'in:starter,growth,business,enterprise'],
            'subscription_status' => ['sometimes', 'required', 'in:active,trialing,grace_period,cancelled,expired,inactive'],
            'plan_renews_at' => ['nullable', 'date'],
            'enabled_modules' => ['sometimes', 'required', 'array'],
            'enabled_modules.*' => ['string', 'max:40'],
        ]);

        $entitlements = app(\Modules\Subscription\Services\EntitlementService::class);
        $updates = [];
        if (array_key_exists('plan', $validated)) {
            $normalizedPlan = $entitlements->normalizePlanId((string) $validated['plan']);
            $updates['plan'] = $normalizedPlan;
            if ($normalizedPlan !== 'starter' && $business->plan_started_at === null) {
                $updates['plan_started_at'] = now();
            }
        }
        if (array_key_exists('subscription_status', $validated)) {
            $updates['subscription_status'] = $validated['subscription_status'];
        }
        if (array_key_exists('plan_renews_at', $validated)) {
            $updates['plan_renews_at'] = $validated['plan_renews_at'];
        }

        if ($updates !== []) {
            if ($business->owner) {
                $entitlements->applyOwnerSubscriptionState($business->owner, $updates, $business);
            } else {
                $business->update($updates);
            }
        }

        $fresh = $business->fresh();

        if (array_key_exists('enabled_modules', $validated)) {
            $fresh = $modules->updateEnabledModules($fresh, $validated['enabled_modules']);
        }

        $audit->log($fresh, $admin, 'admin.company_subscription_modules_updated', $fresh, [
            'plan' => $fresh->plan,
            'subscription_status' => $fresh->subscription_status,
            'enabled_modules' => $modules->enabledFor($fresh),
        ], $request->ip());

        return response()->json([
            'company' => $fresh->load('owner:id,name,email')->loadCount('users'),
            'enabled_modules' => $modules->enabledFor($fresh),
        ]);
    }

    public function triggerBackup(
        Request $request,
        Business $business,
        TenantDatabaseManager $tenancy,
        AuditLogger $audit
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $backup = $tenancy->backup(
            $business,
            $admin,
            $validated['notes'] ?? 'Super Admin manual backup'
        );

        $audit->log($business, $admin, 'admin.tenant_backup_created', $backup, [
            'tables_count' => $backup->tables_count,
            'size_bytes' => $backup->size_bytes,
        ], $request->ip());

        return response()->json(['backup' => $backup], 201);
    }

    public function triggerMigrate(
        Request $request,
        Business $business,
        TenantDatabaseManager $tenancy,
        AuditLogger $audit
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        $provisioned = $tenancy->ensureProvisioned($business);
        $exitCode = $tenancy->migrateTenant($provisioned);
        $tables = $tenancy->listTables($provisioned);

        $audit->log($provisioned, $admin, 'admin.tenant_migrated', $provisioned, [
            'exit_code' => $exitCode,
            'tables_count' => count($tables),
        ], $request->ip());

        return response()->json([
            'exit_code' => $exitCode,
            'tables' => $tables,
            'tables_count' => count($tables),
            'message' => 'Tenant migrations completed.',
        ]);
    }

    private function mrrContributionNgn(Business $company): int
    {
        if ($company->status !== 'active') {
            return 0;
        }

        if (in_array($company->subscription_status, ['expired', 'inactive'], true)) {
            return 0;
        }

        return self::PLAN_MRR_NGN[$company->plan ?? 'starter'] ?? 0;
    }

    private function assertSuperAdmin(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_if(
            ! $user || ! $user->is_super_admin || $user->is_suspended,
            403,
            'Platform Super Admin privileges are required.'
        );

        return $user;
    }

    /**
     * @return array<string, int|null>
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
