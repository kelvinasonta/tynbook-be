<?php

namespace Modules\Finance\Copilot\Tools;

use Modules\Finance\Services\BusinessIntelligenceService;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Money;

class GetFinancialPulseTool implements CopilotReadTool
{
    public function __construct(
        private readonly BusinessIntelligenceService $bi,
    ) {}

    public function name(): string
    {
        return 'get_financial_pulse';
    }

    public function description(): string
    {
        return 'Fetch revenue, operating expenses, net cashflow, AR vs AP, and VAT/WHT summary for a date range.';
    }

    public function requiredPermissions(): array
    {
        return ['expenses.view', 'reports.view'];
    }

    public function requiredModule(): ?string
    {
        return 'finance';
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        $business = $ctx->business;
        $currency = $business->currency ?: 'NGN';
        $from = is_string($args['from_date'] ?? null) ? $args['from_date'] : now()->startOfMonth()->toDateString();
        $to = is_string($args['to_date'] ?? null) ? $args['to_date'] : now()->toDateString();

        $dashboard = $this->bi->dashboard($business, $from, $to);
        $pnl = is_array($dashboard['profit_and_loss'] ?? null) ? $dashboard['profit_and_loss'] : [];
        $arVsAp = is_array($dashboard['ar_vs_ap'] ?? null) ? $dashboard['ar_vs_ap'] : [];

        return [
            'currency' => $currency,
            'period' => ['from' => $from, 'to' => $to],
            'invoiced_billed_formatted' => Money::formatCurrency((int) ($pnl['invoiced_billed_kobo'] ?? 0), $currency),
            'cash_collected_formatted' => Money::formatCurrency((int) ($pnl['cash_collected_kobo'] ?? 0), $currency),
            'operating_expenses_formatted' => Money::formatCurrency((int) ($pnl['operating_expenses_kobo'] ?? 0), $currency),
            'net_cash_profit_formatted' => Money::formatCurrency((int) ($pnl['net_cash_profit_kobo'] ?? 0), $currency),
            'open_receivables_formatted' => Money::formatCurrency((int) ($arVsAp['open_receivables_kobo'] ?? 0), $currency),
            'pending_payables_formatted' => Money::formatCurrency((int) ($arVsAp['pending_payables_kobo'] ?? 0), $currency),
        ];
    }
}
