<?php

namespace Modules\Invoicing\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Subscription\Services\EntitlementService;
use Modules\Invoicing\Services\RecurringInvoiceService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

class RecurringInvoiceQueryService
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly RecurringInvoiceService $recurringService,
    ) {}

    public function ensureEntitled(Business $business): ?JsonResponse
    {
        $plan = $this->entitlements->planFor($business);
        $allowed = array_key_exists('recurring_invoices', $plan)
            ? (bool) $plan['recurring_invoices']
            : in_array($plan['id'] ?? 'starter', ['growth', 'business'], true);

        if (! $allowed) {
            return response()->json([
                'message' => 'Recurring invoices require the Growth or Business plan.',
            ], 402);
        }

        return null;
    }

    /**
     * @return array{
     *   paginator: LengthAwarePaginator,
     *   summary: array<string, int>
     * }
     */
    public function paginateWithSummary(
        Business $business,
        ?string $status,
        ?string $frequency,
        string $search,
        int $perPage
    ): array {
        $search = trim($search);

        $paginator = RecurringInvoice::where('business_id', $business->id)
            ->when(
                $status && $status !== 'all',
                fn ($q) => $q->where('status', $status)
            )
            ->when(
                $frequency && $frequency !== 'all',
                fn ($q) => $q->where('frequency', $frequency)
            )
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('title', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($cq) => $cq
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%"));
                });
            })
            ->with([
                'customer:id,uuid,name,company_name,email,phone',
                'template:id,uuid,name,type,style',
            ])
            ->withCount('invoices')
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'paused' THEN 1 WHEN 'completed' THEN 2 ELSE 3 END")
            ->orderBy('next_billing_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (RecurringInvoice $schedule) => $this->recurringService->hydrateComputed($schedule));

        $allForSummary = RecurringInvoice::where('business_id', $business->id)->get();
        $activeCount = 0;
        $pausedCount = 0;
        $completedCount = 0;
        $cancelledCount = 0;
        $totalGenerated = 0;
        $estimatedMrrKobo = 0;

        foreach ($allForSummary as $row) {
            $totalGenerated += (int) $row->generated_count;
            if ($row->status === RecurringInvoice::STATUS_ACTIVE) {
                $activeCount++;
                $estimatedMrrKobo += $this->recurringService->estimateScheduleTotals($row)['monthly_equivalent_kobo'];
            } elseif ($row->status === RecurringInvoice::STATUS_PAUSED) {
                $pausedCount++;
            } elseif ($row->status === RecurringInvoice::STATUS_COMPLETED) {
                $completedCount++;
            } elseif ($row->status === RecurringInvoice::STATUS_CANCELLED) {
                $cancelledCount++;
            }
        }

        return [
            'paginator' => $paginator,
            'summary' => [
                'active_count' => $activeCount,
                'paused_count' => $pausedCount,
                'completed_count' => $completedCount,
                'cancelled_count' => $cancelledCount,
                'total_generated_count' => $totalGenerated,
                'estimated_mrr_kobo' => $estimatedMrrKobo,
            ],
        ];
    }

    public function loadDetail(RecurringInvoice $recurringInvoice): RecurringInvoice
    {
        $recurringInvoice->load([
            'customer:id,uuid,name,company_name,email,phone,payment_terms_days',
            'template:id,uuid,name,type,style',
            'creator:id,name,email',
            'invoices' => fn ($q) => $q->latest('issue_date')->latest('id')->limit(25),
        ]);

        return $this->recurringService->hydrateComputed($recurringInvoice);
    }

    /**
     * @return array{recurring_invoice: RecurringInvoice, paginator: LengthAwarePaginator}
     */
    public function paginateHistory(RecurringInvoice $recurringInvoice, int $perPage): array
    {
        $paginator = $recurringInvoice->invoices()
            ->with('customer:id,name,company_name')
            ->latest('issue_date')
            ->latest('id')
            ->paginate($perPage);

        return [
            'recurring_invoice' => $this->recurringService->hydrateComputed(
                $recurringInvoice->load(['customer:id,name,company_name,email,phone', 'template:id,name,type,style'])
            ),
            'paginator' => $paginator,
        ];
    }
}
