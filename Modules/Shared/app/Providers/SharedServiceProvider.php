<?php

namespace Modules\Shared\Providers;

use Modules\Shared\Console\Commands\RunTenantsBackupCommand;
use Modules\Shared\Console\Commands\RunTenantsDropCommand;
use Modules\Shared\Console\Commands\RunTenantsMigrateCommand;
use Modules\Shared\Console\Commands\RunTenantsProvisionCommand;
use Modules\Shared\Console\Commands\RunTenantsRestoreCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class SharedServiceProvider extends ModuleServiceProvider
{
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
