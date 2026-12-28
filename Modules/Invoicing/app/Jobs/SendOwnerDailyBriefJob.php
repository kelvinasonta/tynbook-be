<?php

namespace Modules\Invoicing\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Modules\Invoicing\Services\OwnerDailyBriefService;
use Modules\Workspace\Models\Business;

class SendOwnerDailyBriefJob implements ShouldBeUnique, ShouldQueueAfterCommit
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public int $uniqueFor = 300;

    public function __construct(
        public readonly ?int $businessId = null,
        public readonly bool $forceHourMatch = false,
    ) {}

    public function uniqueId(): string
    {
        return 'owner_daily_brief:'.($this->businessId ?? 'all');
    }

    public function handle(OwnerDailyBriefService $briefService): int
    {
        $sent = 0;

        Business::query()
            ->when($this->businessId !== null, fn ($q) => $q->where('id', $this->businessId))
            ->where('status', 'active')
            ->where('owner_daily_brief_enabled', true)
            ->with('owner')
            ->chunkById(50, function ($businesses) use ($briefService, &$sent): void {
                foreach ($businesses as $business) {
                    $owner = $business->owner;
                    if (! $owner || ! $owner->whatsapp_phone || ! $owner->whatsapp_verified_at) {
                        continue;
                    }

                    $tz = $business->owner_daily_brief_timezone ?: ($business->timezone ?: 'Africa/Lagos');
                    $nowLocal = now($tz);
                    $targetHour = max(0, min(23, (int) ($business->owner_daily_brief_hour ?? 8)));

                    if (! $this->forceHourMatch && (int) $nowLocal->hour !== $targetHour) {
                        continue;
                    }

                    $dedupKey = "owner_brief:sent:{$business->id}:".$nowLocal->toDateString();
                    if (! $this->forceHourMatch && ! Cache::add($dedupKey, 1, 86400)) {
                        continue;
                    }

                    if ($briefService->sendBrief($business)) {
                        $sent++;
                    }
                }
            });

        return $sent;
    }
}
