<?php

namespace Modules\Operations\Providers;

use Modules\Operations\Copilot\Tools\GetTeamDirectoryTool;
use Modules\Operations\Copilot\Tools\GetWorkspaceOperationsSummaryTool;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;

class OperationsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->afterResolving(CopilotReadToolRegistry::class, function (CopilotReadToolRegistry $registry): void {
            $registry->register($this->app->make(GetTeamDirectoryTool::class));
            $registry->register($this->app->make(GetWorkspaceOperationsSummaryTool::class));
        });
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Operations';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'operations';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    // protected array $commands = [];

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
     * Each one is registered as "module:operations:{key}".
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
