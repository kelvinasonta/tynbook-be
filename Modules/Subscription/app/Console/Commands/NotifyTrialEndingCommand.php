<?php

namespace Modules\Subscription\Console\Commands;

use Illuminate\Console\Command;
use Modules\Notifications\Models\EmailLog;
use Modules\Subscription\Events\SubscriptionTrialEndingEvent;
use Modules\Workspace\Models\Business;

class NotifyTrialEndingCommand extends Command
{
    protected $signature = 'tynbook:notify-trial-ending {--days=3 : Look-ahead window in days}';

    protected $description = 'Queue reminder emails for workspaces whose trial ends within the look-ahead window.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $now = now();
        $until = $now->copy()->addDays($days);

        $sent = 0;

        Business::query()
            ->where('subscription_status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->whereBetween('trial_ends_at', [$now, $until])
            ->with('owner')
            ->chunkById(100, function ($businesses) use ($now, &$sent): void {
                foreach ($businesses as $business) {
                    $alreadySent = EmailLog::query()
                        ->where('business_id', $business->id)
                        ->where('template_slug', 'subscription_trial_ending')
                        ->where('created_at', '>=', $now->copy()->subDays(7))
                        ->exists();

                    if ($alreadySent) {
                        continue;
                    }

                    SubscriptionTrialEndingEvent::dispatch($business);
                    $sent++;
                }
            });

        $this->info("Queued {$sent} trial-ending reminder(s).");

        return self::SUCCESS;
    }
}
