<?php

namespace Modules\Invoicing\Jobs;

use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Invoicing\Services\RecurringInvoiceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

class GenerateRecurringInvoiceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $recurringInvoiceId,
        public readonly ?string $frontendUrl = null,
    ) {}

    /**
     * Exponential retry backoff in seconds.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(RecurringInvoiceService $service): void
    {
        $schedule = RecurringInvoice::with(['business.owner', 'customer'])
            ->find($this->recurringInvoiceId);

        if (! $schedule) {
            return;
        }

        $service->generateNextInvoice($schedule, null, $this->frontendUrl);
    }

    public function failed(?Throwable $exception): void
    {
        $schedule = RecurringInvoice::find($this->recurringInvoiceId);
        if (! $schedule) {
            return;
        }

        $schedule->update([
            'last_error' => Str::limit(
                $exception?->getMessage() ?? 'Recurring invoice generation failed after retries.',
                500
            ),
        ]);
    }
}
