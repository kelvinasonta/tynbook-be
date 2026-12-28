<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('tynbook:check-broken-promises', function () {
    $count = app(\Modules\Invoicing\Jobs\CheckBrokenPromisesJob::class)->handle(
        app(\Modules\Shared\Services\AuditLogger::class),
    );
    $this->info("Processed {$count} broken payment promise(s).");
})->purpose('Detect broken customer promises to pay and notify workspace owners');

Artisan::command('tynbook:evaluate-chaser-waterfall', function () {
    $count = app(\Modules\Invoicing\Jobs\EvaluateChaserWaterfallJob::class)->handle(
        app(\Modules\Notifications\Actions\TriggerChaserWaterfallFallbackAction::class),
    );
    $this->info("Triggered {$count} chaser waterfall fallback(s).");
})->purpose('Trigger SMS/Email fallback for undelivered WhatsApp payment reminders');

Artisan::command('tynbook:recalculate-payer-profiles', function () {
    $count = app(\Modules\Invoicing\Jobs\RecalculatePayerProfilesJob::class)->handle(
        app(\Modules\Invoicing\Services\PayerBehaviorScoringService::class),
    );
    $this->info("Recalculated {$count} customer payment profile(s).");
})->purpose('Recalculate behavioral payer scoring profiles nightly');

Artisan::command('tynbook:send-owner-briefs', function () {
    $count = app(\Modules\Invoicing\Jobs\SendOwnerDailyBriefJob::class)->handle(
        app(\Modules\Invoicing\Services\OwnerDailyBriefService::class),
    );
    $this->info("Dispatched {$count} owner daily WhatsApp brief(s).");
})->purpose('Send daily 8:00 AM WhatsApp collections brief to opted-in workspace owners');

Artisan::command('tynbook:escalate-overdue-approvals {--hours=24 : Minimum pending hours before escalation}', function () {
    $hours = max(1, (int) $this->option('hours'));
    $workflows = app(\Modules\Workspace\Services\ApprovalWorkflowService::class);
    $total = 0;

    \Modules\Workspace\Models\Business::query()
        ->where('status', 'active')
        ->chunkById(50, function ($businesses) use ($workflows, $hours, &$total): void {
            foreach ($businesses as $business) {
                $total += $workflows->escalateOverdueApprovals($business, $hours);
            }
        });

    $this->info("Escalated {$total} overdue approval request(s).");
})->purpose('Trigger workflow escalations for pending approval requests overdue past threshold');

Schedule::command('tynbook:escalate-overdue-approvals')->hourly()->withoutOverlapping();
Schedule::command('tynbook:run-chasers')->hourly()->withoutOverlapping();
Schedule::command('tynbook:evaluate-chaser-waterfall')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('tynbook:send-owner-briefs')->hourly()->withoutOverlapping();
Schedule::command('tynbook:recalculate-payer-profiles')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('tynbook:check-broken-promises')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('tynbook:run-recurring')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('tynbook:run-recurring-bills')->dailyAt('06:15')->withoutOverlapping();
Schedule::command('tynbook:apply-late-fees')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('tynbook:dispatch-scheduled-invoices')->everyMinute()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('tynbook:purge-deleted-accounts')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('tynbook:notify-trial-ending')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('tynbook:enforce-subscription-expirations')->hourly()->withoutOverlapping();
Schedule::command('auth:clear-resets')->hourly()->withoutOverlapping();
