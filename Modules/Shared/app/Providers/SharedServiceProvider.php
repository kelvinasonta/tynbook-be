<?php

namespace Modules\Shared\Providers;

use Illuminate\Support\Facades\Queue;
use Modules\Shared\Console\Commands\RunTenantsBackupCommand;
use Modules\Shared\Console\Commands\RunTenantsDropCommand;
use Modules\Shared\Console\Commands\RunTenantsMigrateCommand;
use Modules\Shared\Console\Commands\RunTenantsProvisionCommand;
use Modules\Shared\Console\Commands\RunTenantsRestoreCommand;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Nwidart\Modules\Support\ModuleServiceProvider;

class SharedServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(CopilotSkillRegistry::class);
        $this->app->singleton(CopilotReadToolRegistry::class);
        $this->app->scoped(TenantDatabaseManager::class);
    }

    public function boot(): void
    {
        parent::boot();

        $resetTenancy = function (): void {
            if ($this->app->resolved(TenantDatabaseManager::class)) {
                $this->app->make(TenantDatabaseManager::class)->resetState();
            }
        };

        $this->app->terminating($resetTenancy);
        Queue::after($resetTenancy);
        Queue::failing($resetTenancy);
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Shared';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'shared';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        RunTenantsBackupCommand::class,
        RunTenantsDropCommand::class,
        RunTenantsMigrateCommand::class,
        RunTenantsProvisionCommand::class,
        RunTenantsRestoreCommand::class,
    ];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Health indicators to register with nwidart/laravel-actuator.
     * Each one is registered as "module:shared:{key}".
     *
     * @var array<string, class-string|array{0: class-string, 1?: array<string, mixed>}>
     */
    // protected array $healthIndicators = [];

    /**
     * Define module schedules.
     * 
     * @param $schedule
     */
    // protected function configureSchedules(Schedule $schedule): void
    // {
    //     $schedule->command('inspire')->hourly();
    // }
}
