<?php

namespace Modules\Customers\Copilot\Tools;

use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Money;

class GetTopCustomersTool implements CopilotReadTool
{
    public function name(): string
    {
        return 'get_top_customers';
    }

    public function description(): string
    {
        return 'Rank customers by total paid revenue, invoice count, repeat business, and overdue rate.';
    }

    public function requiredPermissions(): array
    {
        return ['customers.view', 'invoices.view'];
    }

    public function requiredModule(): ?string
    {
        return 'invoicing';
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        if (! $ctx->isModuleEnabled('customers')) {
            return [
                'currency' => $ctx->business->currency ?: 'NGN',
                'total_customers_in_workspace' => 0,
                'top_customers' => [],
            ];
        }
        $business = $ctx->business;
        $limit = max(1, min(20, (int) ($args['limit'] ?? 5)));
        $currency = $business->currency ?: 'NGN';

        $rows = DB::table('invoices')
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.business_id', $business->id)
            ->where('invoices.document_type', 'invoice')
            ->whereNotIn('invoices.status', ['draft', 'void'])
            ->groupBy('customers.id', 'customers.name', 'customers.company_name', 'customers.email', 'customers.created_at')
            ->select([
                'customers.id as customer_id',
                'customers.name',
                'customers.company_name',
                'customers.email',
                'customers.created_at as customer_since',
            ])
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('COALESCE(SUM(invoices.paid_kobo), 0) as total_paid_kobo')
            ->selectRaw('COALESCE(SUM(invoices.net_payable_kobo), 0) as total_billed_kobo')
            ->selectRaw("COALESCE(SUM(CASE WHEN invoices.status = 'paid' THEN 1 ELSE 0 END), 0) as paid_invoices_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN invoices.status = 'overdue' THEN 1 ELSE 0 END), 0) as overdue_invoices_count")
            ->orderByDesc('total_paid_kobo')
            ->orderByDesc('invoice_count')
            ->limit($limit)
            ->get();

        $customers = $rows->map(function (object $r) use ($currency): array {
            $totalPaid = (int) $r->total_paid_kobo;
            $invCount = (int) $r->invoice_count;
            $paidCount = (int) $r->paid_invoices_count;
            $overdueCount = (int) $r->overdue_invoices_count;
            $onTimeRate = $invCount > 0 ? round((($invCount - $overdueCount) / $invCount) * 100, 1) : 0.0;

            return [
                'customer_id' => (int) $r->customer_id,
                'name' => $r->company_name ?: $r->name,
                'contact_name' => $r->name,
                'email' => $r->email,
                'customer_since' => $r->customer_since ? substr((string) $r->customer_since, 0, 10) : null,
                'invoice_count' => $invCount,
                'paid_invoices_count' => $paidCount,
                'overdue_invoices_count' => $overdueCount,
                'on_time_rate_percent' => $onTimeRate,
                'total_paid_kobo' => $totalPaid,
                'total_paid_formatted' => Money::formatCurrency($totalPaid, $currency),
            ];
        })->values()->all();

        return [
            'currency' => $currency,
            'total_customers_in_workspace' => Customer::where('business_id', $business->id)->count(),
            'top_customers' => $customers,
        ];
    }
}
