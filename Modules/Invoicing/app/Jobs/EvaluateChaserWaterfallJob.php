<?php

namespace Modules\Invoicing\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notifications\Actions\TriggerChaserWaterfallFallbackAction;
use Modules\Notifications\Models\ChaserLog;
use Modules\Shared\Support\SecurityHelpers;

class EvaluateChaserWaterfallJob implements ShouldBeUnique, ShouldQueueAfterCommit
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
        return 'chaser_waterfall:'.($this->businessId ?? 'all');
    }

    public function handle(TriggerChaserWaterfallFallbackAction $fallback): int
    {
        $triggered = 0;
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl();

        ChaserLog::query()
            ->when($this->businessId !== null, fn ($q) => $q->where('business_id', $this->businessId))
            ->where('channel', 'whatsapp')
            ->whereIn('delivery_status', ['queued', 'sent', 'failed'])
            ->whereNull('delivered_at')
            ->whereNull('read_at')
            ->whereNull('fallback_parent_log_id')
            ->whereHas('rule', fn ($rq) => $rq->where('fallback_enabled', true))
            ->with('rule')
            ->chunkById(100, function ($logs) use ($fallback, $frontendUrl, &$triggered): void {
                foreach ($logs as $log) {
                    $delayHours = max(1, (int) ($log->rule?->fallback_after_hours ?? 4));
                    $sentAnchor = $log->sent_at ?? $log->created_at;

                    if (! $sentAnchor || $sentAnchor->gt(now()->subHours($delayHours))) {
                        continue;
                    }

                    $triggered += $fallback->execute($log, $frontendUrl);
                }
            });

        return $triggered;
    }
}
