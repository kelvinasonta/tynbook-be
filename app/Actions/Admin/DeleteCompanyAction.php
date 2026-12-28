<?php

namespace App\Actions\Admin;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;

class DeleteCompanyAction
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(User $admin, Business $business, bool $forceOrPermanent, ?string $ipAddress = null): array
    {
        $shouldHardDelete = $business->status === 'suspended' || $forceOrPermanent;

        $this->tenancy->dropTenantSchema($business);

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

            return [
                'deleted' => true,
                'mode' => 'deleted',
                'message' => 'Company and isolated tenant schema permanently deleted.',
            ];
        }

        $business->update([
            'status' => 'archived',
            'tenant_schema' => null,
        ]);

        $fresh = $business->fresh();

        $this->audit->log($fresh, $admin, 'admin.company_archived', $fresh, [
            'name' => $fresh->name,
        ], $ipAddress);

        return [
            'deleted' => true,
            'mode' => 'archived',
            'company' => $fresh,
            'message' => 'Company archived and tenant schema dropped.',
        ];
    }
}
