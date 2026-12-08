<?php

namespace Modules\Workspace\Services;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\Schema;

class DataOwnershipService
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getOverview(Business $business): array
    {
        [$expensesCount, $documentsCount] = $this->tenancy->runForBusiness($business, function (): array {
            $exp = Schema::connection('tenant')->hasTable('expenses') ? Expense::count() : 0;
            $doc = Schema::connection('tenant')->hasTable('company_documents') ? CompanyDocument::count() : 0;

            return [$exp, $doc];
        });

        return [
            'organization' => [
                'id' => $business->id,
                'name' => $business->name,
                'status' => $business->status,
                'currency' => $business->currency ?: 'NGN',
                'audit_retention_days' => (int) ($business->audit_retention_days ?: 2555),
                'closure_requested_at' => $business->closure_requested_at?->toIso8601String(),
                'closure_scheduled_for' => $business->closure_scheduled_for?->toIso8601String(),
                'closure_reason' => $business->closure_reason,
            ],
            'dataset_counts' => [
                'customers' => $business->customers()->count(),
                'invoices' => $business->invoices()->count(),
                'payments' => $business->payments()->count(),
                'receipts' => $business->receipts()->count(),
                'expenses' => $expensesCount,
                'documents' => $documentsCount,
                'audit_logs' => AuditLog::where('business_id', $business->id)->count(),
            ],
            'policy' => [
                'portability_guarantee' => 'Every workspace retains full ownership of all financial, customer, document, and operational records and may export any dataset in open CSV, JSON, or ZIP formats without lock-in.',
                'statutory_retention_guidance' => 'In accordance with Nigerian tax and corporate record-keeping obligations (CAMA / FIRS 6-to-7-year retention), financial and audit logs default to 2,555 days (7 years) retention.',
                'closure_grace_days' => 30,
                'closure_rules' => [
                    'Only the workspace owner may request account closure or permanent deletion.',
                    'Account closure initiates a 30-day grace window during which full data exports remain downloadable and closure can be cancelled.',
                    'Permanent purge drops the company-isolated database schema (tenant_{id}), deletes private vault documents and uploaded logos, and removes workspace records irreversibly.',
                    'Immediate permanent deletion requires confirming the exact organization name and acknowledging prior data export.',
                ],
            ],
        ];
    }
}
