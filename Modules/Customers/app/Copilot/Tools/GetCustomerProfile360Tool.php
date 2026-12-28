<?php

namespace Modules\Customers\Copilot\Tools;

use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Money;
use Modules\Shared\Support\SecurityHelpers;

class GetCustomerProfile360Tool implements CopilotReadTool
{
    public function name(): string
    {
        return 'get_customer_profile_360';
    }

    public function description(): string
    {
        return 'Fetch a 360-degree profile for a named customer: invoices, total paid, balance, and recent payments.';
    }

    public function requiredPermissions(): array
    {
        return ['customers.view'];
    }

    public function requiredModule(): ?string
    {
        return 'customers';
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        $business = $ctx->business;
        $queryName = trim((string) ($args['customer_name'] ?? $args['query'] ?? ''));
        $currency = $business->currency ?: 'NGN';

        if ($queryName === '') {
            return ['found' => false, 'message' => 'No customer name provided.'];
        }

        $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($queryName, '!')).'%';
        $customer = Customer::where('business_id', $business->id)
            ->where(function ($q) use ($pattern): void {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
            })
            ->first();

        if (! $customer) {
            return ['found' => false, 'query' => $queryName];
        }

        $profile = [
            'found' => true,
            'customer_id' => $customer->id,
            'name' => $customer->company_name ?: $customer->name,
            'contact_name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
        ];

        if ($ctx->isModuleEnabled('invoicing') && ($ctx->hasPermission('invoices.view') || $ctx->hasPermission('reports.view'))) {
            $invAgg = DB::table('invoices')
                ->where('business_id', $business->id)
                ->where('customer_id', $customer->id)
                ->where('document_type', 'invoice')
                ->whereNotIn('status', ['draft', 'void'])
                ->selectRaw('COUNT(*) as invoice_count')
                ->selectRaw('COALESCE(SUM(paid_kobo), 0) as total_paid_kobo')
                ->selectRaw('COALESCE(SUM(net_payable_kobo), 0) as total_billed_kobo')
                ->first();

            $totalPaid = (int) ($invAgg->total_paid_kobo ?? 0);
            $totalBilled = (int) ($invAgg->total_billed_kobo ?? 0);
            $balance = max(0, $totalBilled - $totalPaid);

            $profile['invoice_count'] = (int) ($invAgg->invoice_count ?? 0);
            $profile['total_paid_kobo'] = $totalPaid;
            $profile['total_paid_formatted'] = Money::formatCurrency($totalPaid, $currency);
            $profile['balance_kobo'] = $balance;
            $profile['balance_formatted'] = Money::formatCurrency($balance, $currency);
        }

        if ($ctx->isModuleEnabled('payments') && ($ctx->hasPermission('payments.view') || $ctx->hasPermission('reports.view'))) {
            $profile['recent_payments'] = DB::table('payments')
                ->where('business_id', $business->id)
                ->where('customer_id', $customer->id)
                ->where('status', 'confirmed')
                ->orderByDesc('paid_at')
                ->limit(5)
                ->get(['amount_kobo', 'method', 'paid_at'])
                ->map(fn (object $p): array => [
                    'amount_formatted' => Money::formatCurrency((int) $p->amount_kobo, $currency),
                    'method' => (string) $p->method,
                    'paid_at' => $p->paid_at ? substr((string) $p->paid_at, 0, 10) : null,
                ])
                ->all();
        }

        return $profile;
    }
}
