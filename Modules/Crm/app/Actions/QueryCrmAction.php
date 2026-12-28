<?php

namespace Modules\Crm\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Models\User;
use Modules\Crm\Data\ActivityFilterData;
use Modules\Crm\Data\DealFilterData;
use Modules\Crm\Data\LeadFilterData;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Crm\Models\CrmActivity;
use Modules\Crm\Models\Deal;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\SalesOrder;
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
            ->selectRaw(
                'stage, COUNT(*) as count, COALESCE(SUM(value_kobo), 0) as total_value_kobo, '
                .'COALESCE(SUM(ROUND(value_kobo * probability / 100.0)), 0) as weighted_value_kobo'
            )
            ->groupBy('stage')
            ->get()
            ->map(fn ($row): array => [
                'stage' => (string) $row->stage,
                'count' => (int) $row->count,
                'total_value_kobo' => (int) $row->total_value_kobo,
                'weighted_value_kobo' => (int) $row->weighted_value_kobo,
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
        $totalLeads = (int) $leadsByStage->sum('count');
        $convertedLeadsCount = (int) ($leadsByStage->firstWhere('stage', 'converted')['count'] ?? 0);
        $leadsTotalKobo = (int) $leadsByStage
            ->filter(fn (array $row): bool => ! in_array($row['stage'], ['lost', 'disqualified'], true))
            ->sum('total_value_kobo');

        $totalDeals = (int) $dealsByStage->sum('count');
        $openDealsRows = $dealsByStage->filter(
            fn (array $row): bool => ! in_array($row['stage'], ['closed_won', 'closed_lost'], true)
        );
        $openDealsCount = (int) $openDealsRows->sum('count');
        $openDealsPipelineKobo = (int) $openDealsRows->sum('total_value_kobo');
        $weightedPipelineKobo = (int) $openDealsRows->sum('weighted_value_kobo');
        $closedWonCount = (int) ($dealsByStage->firstWhere('stage', 'closed_won')['count'] ?? 0);
        $closedLostCount = (int) ($dealsByStage->firstWhere('stage', 'closed_lost')['count'] ?? 0);
        $closedDecidedCount = $closedWonCount + $closedLostCount;
        $dealsTotalKobo = (int) $dealsByStage->sum('total_value_kobo');
        $dealsWonKobo = (int) ($dealsByStage->firstWhere('stage', 'closed_won')['total_value_kobo'] ?? 0);
        $winRatePct = $closedDecidedCount > 0 ? round(($closedWonCount / $closedDecidedCount) * 100, 1) : 0.0;
        $leadConversionRatePct = $totalLeads > 0 ? round(($convertedLeadsCount / $totalLeads) * 100, 1) : 0.0;

        return [
            'leads_by_stage' => $leadsByStage,
            'deals_by_stage' => $dealsByStage,
            'overdue_follow_ups' => $overdueTotal,
            'overdue_leads_count' => $overdueLeadsCount,
            'overdue_activities_count' => $overdueActivitiesCount,
            'summary' => [
                'total_leads' => $totalLeads,
                'converted_leads_count' => $convertedLeadsCount,
                'lead_conversion_rate_pct' => $leadConversionRatePct,
                'leads_pipeline_kobo' => $leadsTotalKobo,
                'total_deals' => $totalDeals,
                'open_deals_count' => $openDealsCount,
                'open_deals_pipeline_kobo' => $openDealsPipelineKobo,
                'weighted_pipeline_kobo' => $weightedPipelineKobo,
                'deals_pipeline_kobo' => $dealsTotalKobo,
                'closed_won_count' => $closedWonCount,
                'closed_lost_count' => $closedLostCount,
                'win_rate_pct' => $winRatePct,
                'deals_won_kobo' => $dealsWonKobo,
                'overdue_follow_ups' => $overdueTotal,
            ],
        ];
    }

    public function paginateLeads(Business $business, LeadFilterData $filter): LengthAwarePaginator
    {
        $search = trim($filter->search);

        $paginator = Lead::query()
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

        $items = collect($paginator->items());
        $convertedCustomerIds = $items->pluck('converted_customer_id')->filter()->unique()->values()->all();
        $customersById = $convertedCustomerIds !== []
            ? Customer::where('business_id', $business->id)
                ->whereIn('id', $convertedCustomerIds)
                ->get(['id', 'uuid', 'name', 'company_name'])
                ->keyBy('id')
            : collect();

        $assigneeIds = $items->pluck('assigned_to')->filter()->unique()->values()->all();
        $usersById = $assigneeIds !== []
            ? User::whereIn('id', $assigneeIds)->get(['id', 'uuid', 'name', 'first_name', 'last_name'])->keyBy('id')
            : collect();

        $paginator->through(function (Lead $lead) use ($customersById, $usersById): Lead {
            $convertedCustomer = $lead->converted_customer_id
                ? $customersById->get($lead->converted_customer_id)
                : null;
            $assignee = $lead->assigned_to ? $usersById->get($lead->assigned_to) : null;
            $lead->setAttribute('converted_customer_uuid', $convertedCustomer?->uuid);
            $lead->setAttribute('converted_customer', $convertedCustomer);
            $lead->setAttribute('assigned_user', $assignee ? [
                'id' => $assignee->uuid ?? $assignee->id,
                'name' => $assignee->name,
            ] : null);

            return $lead;
        });

        return $paginator;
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

        $items = collect($paginator->items());
        $customerIds = $items->pluck('customer_id')->filter()->unique()->values()->all();
        $customersById = $customerIds !== []
            ? Customer::where('business_id', $business->id)
                ->whereIn('id', $customerIds)
                ->get(['id', 'uuid', 'name', 'company_name', 'email', 'phone'])
                ->keyBy('id')
            : collect();

        $leadIds = $items->pluck('lead_id')->filter()->unique()->values()->all();
        $leadsById = $leadIds !== []
            ? Lead::whereIn('id', $leadIds)->get(['id', 'name', 'company_name'])->keyBy('id')
            : collect();

        $ownerIds = $items->pluck('owner_id')->filter()->unique()->values()->all();
        $ownersById = $ownerIds !== []
            ? User::whereIn('id', $ownerIds)->get(['id', 'uuid', 'name', 'first_name', 'last_name'])->keyBy('id')
            : collect();

        $paginator->through(function (Deal $deal) use ($customersById, $leadsById, $ownersById): Deal {
            if ($deal->customer_id !== null && $customersById->has($deal->customer_id)) {
                $deal->setAttribute('customer', $customersById->get($deal->customer_id));
            }
            if ($deal->lead_id !== null && $leadsById->has($deal->lead_id)) {
                $deal->setAttribute('lead', $leadsById->get($deal->lead_id));
            }
            if ($deal->owner_id !== null && $ownersById->has($deal->owner_id)) {
                $owner = $ownersById->get($deal->owner_id);
                $deal->setAttribute('owner', [
                    'id' => $owner->uuid ?? $owner->id,
                    'name' => $owner->name,
                ]);
            }

            return $deal;
        });

        return $paginator;
    }

    public function paginateActivities(Business $business, ActivityFilterData $filter): LengthAwarePaginator
    {
        $search = trim($filter->search);

        $paginator = CrmActivity::query()
            ->when($filter->entityType !== null && $filter->entityType !== '', fn ($q) => $q->where('entity_type', $filter->entityType))
            ->when($filter->entityId !== null && $filter->entityId !== '', fn ($q) => $q->where('entity_id', (int) $filter->entityId))
            ->when($filter->activityType && $filter->activityType !== 'all', fn ($q) => $q->where('activity_type', $filter->activityType))
            ->when($filter->pendingOnly, fn ($q) => $q->whereNull('completed_at'))
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($search, '!')).'%';
                $q->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("LOWER(subject) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(body, '')) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->latest('id')
            ->paginate($filter->perPage);

        $items = collect($paginator->items());
        $customerIds = $items->where('entity_type', 'customer')->pluck('entity_id')->filter()->unique()->values()->all();
        $leadIds = $items->where('entity_type', 'lead')->pluck('entity_id')->filter()->unique()->values()->all();
        $dealIds = $items->where('entity_type', 'deal')->pluck('entity_id')->filter()->unique()->values()->all();
        $userIds = $items->pluck('user_id')->filter()->unique()->values()->all();

        $customersById = $customerIds !== []
            ? Customer::where('business_id', $business->id)->whereIn('id', $customerIds)->get(['id', 'uuid', 'name', 'company_name'])->keyBy('id')
            : collect();
        $leadsById = $leadIds !== []
            ? Lead::whereIn('id', $leadIds)->get(['id', 'name', 'company_name'])->keyBy('id')
            : collect();
        $dealsById = $dealIds !== []
            ? Deal::whereIn('id', $dealIds)->get(['id', 'title', 'stage'])->keyBy('id')
            : collect();
        $usersById = $userIds !== []
            ? User::whereIn('id', $userIds)->get(['id', 'uuid', 'name', 'first_name', 'last_name'])->keyBy('id')
            : collect();

        $paginator->through(function (CrmActivity $activity) use ($customersById, $leadsById, $dealsById, $usersById): CrmActivity {
            $label = match ($activity->entity_type) {
                'customer' => ($c = $customersById->get($activity->entity_id))
                    ? ($c->company_name ? "{$c->name} ({$c->company_name})" : $c->name)
                    : "Customer #{$activity->entity_id}",
                'lead' => ($l = $leadsById->get($activity->entity_id))
                    ? ($l->company_name ? "{$l->name} ({$l->company_name})" : $l->name)
                    : "Lead #{$activity->entity_id}",
                'deal' => ($d = $dealsById->get($activity->entity_id))
                    ? $d->title
                    : "Deal #{$activity->entity_id}",
                default => "{$activity->entity_type} #{$activity->entity_id}",
            };

            $activity->setAttribute('entity_label', $label);
            $activity->setAttribute(
                'entity_uuid',
                $activity->entity_type === 'customer' ? $customersById->get($activity->entity_id)?->uuid : null
            );
            $activity->setAttribute('actor_name', $activity->user_id ? $usersById->get($activity->user_id)?->name : null);

            return $activity;
        });

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function showLead(Business $business, int $leadId): array
    {
        $lead = Lead::findOrFail($leadId);
        $convertedCustomer = $lead->converted_customer_id
            ? Customer::where('business_id', $business->id)->find($lead->converted_customer_id, ['id', 'uuid', 'name', 'company_name', 'email', 'phone'])
            : null;
        $assignedUser = $lead->assigned_to
            ? User::find($lead->assigned_to, ['id', 'uuid', 'name', 'first_name', 'last_name'])
            : null;
        $deals = Deal::where('lead_id', $lead->id)->latest('id')->limit(50)->get();
        $activities = CrmActivity::where('entity_type', 'lead')
            ->where('entity_id', $lead->id)
            ->latest('id')
            ->limit(50)
            ->get();

        $lead->setAttribute('converted_customer_uuid', $convertedCustomer?->uuid);
        $lead->setAttribute('converted_customer', $convertedCustomer);
        $lead->setAttribute('assigned_user', $assignedUser ? [
            'id' => $assignedUser->uuid ?? $assignedUser->id,
            'name' => $assignedUser->name,
        ] : null);

        return [
            'lead' => $lead,
            'deals' => $deals,
            'activities' => $activities,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function showDeal(Business $business, int $dealId): array
    {
        $deal = Deal::findOrFail($dealId);
        $customer = $deal->customer_id
            ? Customer::where('business_id', $business->id)->find($deal->customer_id, ['id', 'uuid', 'name', 'company_name', 'email', 'phone'])
            : null;
        $lead = $deal->lead_id
            ? Lead::find($deal->lead_id, ['id', 'name', 'company_name', 'stage'])
            : null;
        $owner = $deal->owner_id
            ? User::find($deal->owner_id, ['id', 'uuid', 'name', 'first_name', 'last_name'])
            : null;
        $activities = CrmActivity::where('entity_type', 'deal')
            ->where('entity_id', $deal->id)
            ->latest('id')
            ->limit(50)
            ->get();

        $deal->setAttribute('customer', $customer);
        $deal->setAttribute('lead', $lead);
        $deal->setAttribute('owner', $owner ? [
            'id' => $owner->uuid ?? $owner->id,
            'name' => $owner->name,
        ] : null);

        return [
            'deal' => $deal,
            'activities' => $activities,
        ];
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
