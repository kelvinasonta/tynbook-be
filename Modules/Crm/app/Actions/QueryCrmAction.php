<?php

namespace Modules\Crm\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Data\ActivityFilterData;
use Modules\Crm\Data\DealFilterData;
use Modules\Crm\Data\LeadFilterData;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Deal;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Shared\Models\Tenant\SalesOrder;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\Business;

class QueryCrmAction
{
    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $leadsByStage = Lead::query()
            ->selectRaw('stage, COUNT(*) as count, COALESCE(SUM(estimated_value_kobo), 0) as total_value_kobo')
            ->groupBy('stage')
            ->get()
            ->map(fn ($row): array => [
                'stage' => (string) $row->stage,
                'count' => (int) $row->count,
                'total_value_kobo' => (int) $row->total_value_kobo,
            ])
            ->values();

        $dealsByStage = Deal::query()
            ->selectRaw('stage, COUNT(*) as count, COALESCE(SUM(value_kobo), 0) as total_value_kobo')
            ->groupBy('stage')
            ->get()
            ->map(fn ($row): array => [
                'stage' => (string) $row->stage,
                'count' => (int) $row->count,
                'total_value_kobo' => (int) $row->total_value_kobo,
            ])
            ->values();

        $now = now();
        $overdueLeadsCount = Lead::query()
            ->whereNull('converted_customer_id')
            ->whereNotIn('stage', ['converted', 'lost', 'disqualified'])
            ->whereNotNull('follow_up_at')
            ->where('follow_up_at', '<', $now)
            ->count();

        $overdueActivitiesCount = CrmActivity::query()
            ->whereNull('completed_at')
            ->whereNotNull('due_at')
            ->where('due_at', '<', $now)
            ->count();

        $overdueTotal = $overdueLeadsCount + $overdueActivitiesCount;
        $totalLeads = $leadsByStage->sum('count');
        $leadsTotalKobo = $leadsByStage->sum('total_value_kobo');
        $totalDeals = $dealsByStage->sum('count');
        $dealsTotalKobo = $dealsByStage->sum('total_value_kobo');
        $dealsWonKobo = (int) ($dealsByStage->firstWhere('stage', 'closed_won')['total_value_kobo'] ?? 0);

        return [
            'leads_by_stage' => $leadsByStage,
            'deals_by_stage' => $dealsByStage,
            'overdue_follow_ups' => $overdueTotal,
            'overdue_leads_count' => $overdueLeadsCount,
            'overdue_activities_count' => $overdueActivitiesCount,
            'summary' => [
                'total_leads' => $totalLeads,
                'leads_pipeline_kobo' => $leadsTotalKobo,
                'total_deals' => $totalDeals,
                'deals_pipeline_kobo' => $dealsTotalKobo,
                'deals_won_kobo' => $dealsWonKobo,
                'overdue_follow_ups' => $overdueTotal,
            ],
        ];
    }

    public function paginateLeads(LeadFilterData $filter): LengthAwarePaginator
    {
        $search = trim($filter->search);

        return Lead::query()
            ->when($filter->stage && $filter->stage !== 'all', fn ($q) => $q->where('stage', $filter->stage))
            ->when($filter->source && $filter->source !== 'all', fn ($q) => $q->where('source', $filter->source))
            ->when($filter->assignedTo !== null && $filter->assignedTo !== '', fn ($q) => $q->where('assigned_to', (int) $filter->assignedTo))
            ->when($filter->hasConverted, function ($q) use ($filter): void {
                if ($filter->converted) {
                    $q->whereNotNull('converted_customer_id');
                } else {
                    $q->whereNull('converted_customer_id');
                }
            })
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
                $q->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->latest('id')
            ->paginate($filter->perPage);
    }

    public function paginateDeals(Business $business, DealFilterData $filter): LengthAwarePaginator
    {
        $search = trim($filter->search);

        $paginator = Deal::query()
            ->when($filter->stage && $filter->stage !== 'all', fn ($q) => $q->where('stage', $filter->stage))
            ->when($filter->customerId !== null && $filter->customerId !== '', fn ($q) => $q->where('customer_id', (int) $filter->customerId))
            ->when($filter->leadId !== null && $filter->leadId !== '', fn ($q) => $q->where('lead_id', (int) $filter->leadId))
            ->when($filter->ownerId !== null && $filter->ownerId !== '', fn ($q) => $q->where('owner_id', (int) $filter->ownerId))
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
                $q->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(notes, '')) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->latest('id')
            ->paginate($filter->perPage);

        $customerIds = collect($paginator->items())
            ->pluck('customer_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $customersById = $customerIds !== []
            ? Customer::where('business_id', $business->id)
                ->whereIn('id', $customerIds)
                ->get(['id', 'name', 'company_name', 'email', 'phone'])
                ->keyBy('id')
            : collect();

        $paginator->through(function (Deal $deal) use ($customersById): Deal {
            if ($deal->customer_id !== null && $customersById->has($deal->customer_id)) {
                $deal->setAttribute('customer', $customersById->get($deal->customer_id));
            }

            return $deal;
        });

        return $paginator;
    }

    public function paginateActivities(ActivityFilterData $filter): LengthAwarePaginator
    {
        return CrmActivity::query()
            ->when($filter->entityType !== null && $filter->entityType !== '', fn ($q) => $q->where('entity_type', $filter->entityType))
            ->when($filter->entityId !== null && $filter->entityId !== '', fn ($q) => $q->where('entity_id', (int) $filter->entityId))
            ->when($filter->activityType && $filter->activityType !== 'all', fn ($q) => $q->where('activity_type', $filter->activityType))
            ->when($filter->pendingOnly, fn ($q) => $q->whereNull('completed_at'))
            ->latest('id')
            ->paginate($filter->perPage);
    }

    /**
     * @return array<string, mixed>
     */
    public function customerStatement(Business $business, Customer $customer): array
    {
        $invoiceBase = Invoice::where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE);

        $invoiceAgg = (clone $invoiceBase)
            ->selectRaw(
                'COUNT(*) as invoices_count, '
                .'COALESCE(SUM(CASE WHEN status NOT IN (?, ?) THEN net_payable_kobo ELSE 0 END), 0) as total_invoiced_kobo, '
                .'COALESCE(SUM(CASE WHEN status NOT IN (?, ?) THEN paid_kobo ELSE 0 END), 0) as total_paid_kobo',
                [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID, Invoice::STATUS_DRAFT, Invoice::STATUS_VOID]
            )
            ->first();

        $invoices = (clone $invoiceBase)->latest('issue_date')->latest('id')->limit(200)->get();

        $paymentBase = Payment::where('business_id', $business->id)->where('customer_id', $customer->id);
        $paymentsCount = (int) (clone $paymentBase)->count();
        $payments = (clone $paymentBase)->with('invoice:id,invoice_number')->latest('paid_at')->latest('id')->limit(200)->get();

        $receiptBase = Receipt::where('business_id', $business->id)->where('customer_id', $customer->id);
        $receiptsCount = (int) (clone $receiptBase)->count();
        $receipts = (clone $receiptBase)->latest('issued_at')->latest('id')->limit(200)->get();

        $salesOrderBase = SalesOrder::where('customer_id', $customer->id);
        $salesOrderAgg = (clone $salesOrderBase)
            ->selectRaw(
                "COUNT(*) as total_count, "
                ."COALESCE(SUM(CASE WHEN status != 'cancelled' THEN total_kobo ELSE 0 END), 0) as active_total_kobo"
            )
            ->first();
        $salesOrders = (clone $salesOrderBase)->with('items')->latest('order_date')->latest('id')->limit(200)->get();

        $dealBase = Deal::where('customer_id', $customer->id);
        $dealAgg = (clone $dealBase)
            ->selectRaw(
                "COUNT(*) as total_count, "
                ."COALESCE(SUM(CASE WHEN stage NOT IN ('closed_won', 'closed_lost') THEN value_kobo ELSE 0 END), 0) as pipeline_kobo, "
                ."COALESCE(SUM(CASE WHEN stage = 'closed_won' THEN value_kobo ELSE 0 END), 0) as won_kobo"
            )
            ->first();
        $deals = (clone $dealBase)->latest('id')->limit(200)->get();

        $leadIds = Lead::where('converted_customer_id', $customer->id)->pluck('id')->all();
        $dealIds = $deals->pluck('id')->all();

        $crmTimeline = CrmActivity::query()
            ->where(function ($q) use ($customer, $leadIds, $dealIds): void {
                $q->where(fn ($sub) => $sub->where('entity_type', 'customer')->where('entity_id', $customer->id));
                if ($leadIds !== []) {
                    $q->orWhere(fn ($sub) => $sub->where('entity_type', 'lead')->whereIn('entity_id', $leadIds));
                }
                if ($dealIds !== []) {
                    $q->orWhere(fn ($sub) => $sub->where('entity_type', 'deal')->whereIn('entity_id', $dealIds));
                }
            })
            ->latest('created_at')
            ->latest('id')
            ->limit(200)
            ->get();

        $totalInvoicedKobo = (int) ($invoiceAgg->total_invoiced_kobo ?? 0);
        $totalPaidKobo = (int) ($invoiceAgg->total_paid_kobo ?? 0);

        return [
            'customer' => $customer,
            'summary' => [
                'total_invoiced_kobo' => $totalInvoicedKobo,
                'total_paid_kobo' => $totalPaidKobo,
                'outstanding_kobo' => max(0, $totalInvoicedKobo - $totalPaidKobo),
                'invoices_count' => (int) ($invoiceAgg->invoices_count ?? 0),
                'payments_count' => $paymentsCount,
                'receipts_count' => $receiptsCount,
                'sales_orders_count' => (int) ($salesOrderAgg->total_count ?? 0),
                'sales_orders_total_kobo' => (int) ($salesOrderAgg->active_total_kobo ?? 0),
                'deals_count' => (int) ($dealAgg->total_count ?? 0),
                'deals_pipeline_kobo' => (int) ($dealAgg->pipeline_kobo ?? 0),
                'deals_won_kobo' => (int) ($dealAgg->won_kobo ?? 0),
            ],
            'invoices' => $invoices,
            'payments' => $payments,
            'receipts' => $receipts,
            'sales_orders' => $salesOrders,
            'deals' => $deals,
            'crm_timeline' => $crmTimeline,
        ];
    }

    public function assertUserInBusiness(Business $business, int $userId, string $field): void
    {
        $isMember = $business->owner_id === $userId
            || $business->users()->where('users.id', $userId)->exists();

        if (! $isMember) {
            throw ValidationException::withMessages([
                $field => ['The selected user does not belong to this organization.'],
            ]);
        }
    }
}
