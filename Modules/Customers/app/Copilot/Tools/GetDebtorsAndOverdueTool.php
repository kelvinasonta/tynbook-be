<?php

namespace Modules\Customers\Copilot\Tools;

use Modules\Customers\Services\DebtorLedgerService;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Money;

class GetDebtorsAndOverdueTool implements CopilotReadTool
{
    public function __construct(
        private readonly DebtorLedgerService $debtors,
    ) {}

    public function name(): string
    {
        return 'get_debtors_and_overdue';
    }

    public function description(): string
    {
        return 'Fetch overdue receivables, aging buckets (current, 1-30, 31-60, 60+ days), and top debtors.';
    }

    public function requiredPermissions(): array
    {
        return ['reports.view', 'invoices.view'];
    }

    public function requiredModule(): ?string
    {
        return 'invoicing';
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        $business = $ctx->business;
        $currency = $business->currency ?: 'NGN';
        $res = $this->debtors->paginateDebtors($business, '', 'overdue', 'overdue_desc', 10, 1);
        $summary = $res['summary'];

        $topDebtors = collect($res['paginator']->items())->map(fn (array $row): array => [
            'customer_id' => $row['customer_id'],
            'name' => $row['company_name'] ?: $row['name'],
            'outstanding_formatted' => Money::formatCurrency((int) $row['outstanding_kobo'], $currency),
            'overdue_formatted' => Money::formatCurrency((int) $row['overdue_kobo'], $currency),
            'max_days_overdue' => $row['max_days_overdue'],
            'overdue_invoices_count' => $row['overdue_invoices_count'],
        ])->values()->all();

        return [
            'currency' => $currency,
            'total_receivables_formatted' => Money::formatCurrency((int) ($summary['total_receivables_kobo'] ?? 0), $currency),
            'overdue_receivables_formatted' => Money::formatCurrency((int) ($summary['overdue_receivables_kobo'] ?? 0), $currency),
            'overdue_debtors_count' => (int) ($summary['overdue_debtors_count'] ?? 0),
            'aging' => $summary['aging'] ?? [],
            'top_overdue_debtors' => $topDebtors,
        ];
    }
}
