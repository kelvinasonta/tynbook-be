<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tynbook:run-chasers')->hourly()->withoutOverlapping();
Schedule::command('tynbook:run-recurring')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('tynbook:run-recurring-bills')->dailyAt('06:15')->withoutOverlapping();
Schedule::command('tynbook:apply-late-fees')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('tynbook:dispatch-scheduled-invoices')->everyMinute()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('tynbook:purge-deleted-accounts')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('tynbook:notify-trial-ending')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('auth:clear-resets')->hourly()->withoutOverlapping();
