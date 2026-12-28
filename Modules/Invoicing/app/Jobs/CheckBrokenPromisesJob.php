<?php

namespace Modules\Invoicing\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Invoicing\Events\PromiseToPayBroken;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\AuditLogger;

class CheckBrokenPromisesJob implements ShouldBeUnique, ShouldQueueAfterCommit
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public int $uniqueFor = 300;

    public function __construct(
        public readonly ?int $businessId = null,
    ) {}

    public function uniqueId(): string
    {
        return 'broken_promises:'.($this->businessId ?? 'all');
    }

    public function handle(AuditLogger $audit): int
    {
        $count = 0;

        $query = Invoice::query()
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotNull('promised_pay_date')
            ->whereNull('promise_broken_notified_at')
            ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->with(['business.owner', 'customer']);

        if ($this->businessId !== null) {
            $query->where('business_id', $this->businessId);
        }

        $query->chunkById(100, function ($invoices) use ($audit, &$count): void {
            foreach ($invoices as $invoice) {
                $business = $invoice->business;
                if (! $business) {
                    continue;
                }

                $tz = $business->timezone ?: 'Africa/Lagos';
                $todayLocal = now($tz)->startOfDay();
                $promisedDate = $invoice->promised_pay_date?->copy()->startOfDay();

                if (! $promisedDate || ! $promisedDate->lt($todayLocal)) {
                    continue;
                }

                $invoice->update([
                    'promise_broken_notified_at' => now(),
                ]);

                if ($business->owner) {
                    $audit->log($business, $business->owner, 'invoice.promise_broken', $invoice, [
                        'invoice_number' => $invoice->invoice_number,
                        'promised_pay_date' => $invoice->promised_pay_date?->toDateString(),
                    ]);
                }

                PromiseToPayBroken::dispatch($business, $invoice->fresh('customer'));
                $count++;
            }
        });

        return $count;
    }
}
