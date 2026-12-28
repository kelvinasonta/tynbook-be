<?php

namespace Modules\Finance\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Finance\Console\Commands\RunRecurringBillsCommand;
use Modules\Finance\Copilot\FinanceCopilotSkill;
use Modules\Finance\Copilot\Tools\GetFinancialPulseTool;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

class FinanceServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(LedgerIntelligenceService::class);
        $this->app->afterResolving(CopilotSkillRegistry::class, function (CopilotSkillRegistry $registry): void {
            $registry->register($this->app->make(FinanceCopilotSkill::class));
        });

        $this->app->afterResolving(CopilotReadToolRegistry::class, function (CopilotReadToolRegistry $registry): void {
            $registry->register($this->app->make(GetFinancialPulseTool::class));
        });
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Finance';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'finance';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        RunRecurringBillsCommand::class,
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
     * Each one is registered as "module:finance:{key}".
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
