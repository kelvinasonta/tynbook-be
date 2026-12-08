<?php

namespace App\Providers;

use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (app()->isProduction()) {
                return;
            }

            if (! in_array($event->command, ['migrate:fresh', 'db:wipe'], true)) {
                return;
            }

            $database = $event->input->hasOption('database') ? $event->input->getOption('database') : null;
            if ($database === 'tenant') {
                return;
            }

            app(TenantDatabaseManager::class)->dropAllTenantDatabases();
        });
    }
}
