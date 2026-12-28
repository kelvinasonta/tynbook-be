<?php

namespace Modules\Invoicing\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Invoicing\Services\PayerBehaviorScoringService;
use Modules\Workspace\Models\Business;

class RecalculatePayerProfilesJob implements ShouldBeUnique, ShouldQueueAfterCommit
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public int $uniqueFor = 600;

    public function __construct(
        public readonly ?int $businessId = null,
    ) {}

    public function uniqueId(): string
    {
        return 'payer_profiles:'.($this->businessId ?? 'all');
    }

    public function handle(PayerBehaviorScoringService $scoring): int
    {
        $total = 0;

        Business::query()
            ->when($this->businessId !== null, fn ($q) => $q->where('id', $this->businessId))
            ->where('status', 'active')
            ->chunkById(50, function ($businesses) use ($scoring, &$total): void {
                foreach ($businesses as $business) {
                    $total += $scoring->recalculateForBusiness($business);
                }
            });

        return $total;
    }
}
