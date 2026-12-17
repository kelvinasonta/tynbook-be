<?php

namespace Modules\Workspace\Actions;

use Illuminate\Support\Facades\Schema;
use Modules\Shared\Models\Tenant\CompanyDocument;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;

class GetDatasetCountsAction
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly QueryAuditLogsAction $auditLogs,
    ) {}

    /**
     * @return array<string, int>
     */
    public function execute(Business $business): array
    {
        [$expensesCount, $documentsCount] = $this->tenancy->runForBusiness($business, function (): array {
            $exp = Schema::connection('tenant')->hasTable('expenses') ? Expense::count() : 0;
            $doc = Schema::connection('tenant')->hasTable('company_documents') ? CompanyDocument::count() : 0;

            return [$exp, $doc];
        });

        return [
            'customers' => $business->customers()->count(),
            'invoices' => $business->invoices()->count(),
            'payments' => $business->payments()->count(),
            'receipts' => $business->receipts()->count(),
            'expenses' => $expensesCount,
            'documents' => $documentsCount,
            'audit_logs' => $this->auditLogs->countForBusiness($business),
        ];
    }
}
