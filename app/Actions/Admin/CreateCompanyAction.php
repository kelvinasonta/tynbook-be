<?php

namespace App\Actions\Admin;

use App\Data\Admin\StoreCompanyData;
use App\Services\Admin\AdminCompanyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\ChaserService;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\RoleService;

class CreateCompanyAction
{
    public function __construct(
        private readonly RoleService $roleService,
        private readonly ChaserService $chasers,
        private readonly TenantDatabaseManager $tenancy,
        private readonly ModuleManager $modules,
        private readonly AuditLogger $audit,
        private readonly AdminCompanyService $companyService,
    ) {}

    /**
     * @return array{company: array<string, mixed>, owner_created: bool}
     */
    public function execute(User $admin, StoreCompanyData $data): array
    {
        [$business, $ownerCreated] = DB::transaction(function () use ($data): array {
            $ownerCreated = false;
            if ($data->ownerId !== null) {
                $owner = User::findOrFail($data->ownerId);
            } else {
                $ownerEmail = strtolower(trim((string) $data->ownerEmail));
                $owner = User::where('email', $ownerEmail)->first();

                if (! $owner) {
                    $owner = User::create([
                        'name' => trim((string) ($data->ownerName ?? '')) ?: Str::before($ownerEmail, '@'),
                        'email' => $ownerEmail,
                        'password' => $data->ownerPassword ?? Str::random(24),
                    ]);
                    $ownerCreated = true;
                }
            }

            $business = Business::create([
                'owner_id' => $owner->id,
                'name' => $data->name,
                'slug' => Business::generateUniqueSlug($data->name),
                'industry' => $data->industry,
                'email' => $data->email ?? $owner->email,
                'phone' => $data->phone,
                'address' => $data->address,
                'rc_number' => $data->rcNumber,
                'tin' => $data->tin,
                'plan' => $data->plan,
                'subscription_status' => $data->subscriptionStatus,
                'plan_started_at' => $data->plan !== 'starter' ? now() : null,
                'status' => 'active',
                'default_vat_rate' => 7.50,
                'default_wht_rate' => 0.00,
                'invoice_prefix' => 'INV',
                'brand_color' => '#1B212D',
                'accent_color' => '#C8EE44',
            ]);

            $this->roleService->ensureDefaultRoles($business);
            $ownerRole = $this->roleService->resolveRole($business, 'owner');

            $business->users()->attach($owner->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);

            if ($owner->active_business_id === null) {
                $owner->forceFill(['active_business_id' => $business->id])->save();
            }

            $this->chasers->seedDefaultRules($business);

            return [$business, $ownerCreated];
        });

        $fresh = $this->tenancy->provision($business->fresh());

        if ($data->enabledModules !== null) {
            $fresh = $this->modules->updateEnabledModules($fresh, $data->enabledModules);
        }

        $this->audit->log($fresh, $admin, 'admin.company_created', $fresh, [
            'name' => $fresh->name,
            'plan' => $fresh->plan,
            'tenant_schema' => $fresh->tenant_schema,
            'owner_created' => $ownerCreated,
        ], $data->ipAddress);

        $fresh->load('owner:id,name,email,is_suspended')->loadCount(['users', 'invoices', 'payments']);

        return [
            'company' => [
                ...$fresh->toArray(),
                'enabled_modules' => $this->modules->enabledFor($fresh),
                'mrr_contribution_ngn' => $this->companyService->mrrContributionNgn($fresh),
            ],
            'owner_created' => $ownerCreated,
        ];
    }
}
