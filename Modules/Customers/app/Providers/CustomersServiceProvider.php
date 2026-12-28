<?php

namespace Modules\Customers\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Customers\Copilot\CustomersCopilotSkill;
use Modules\Customers\Copilot\Tools\GetCustomerProfile360Tool;
use Modules\Customers\Copilot\Tools\GetDebtorsAndOverdueTool;
use Modules\Customers\Copilot\Tools\GetTopCustomersTool;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

class CustomersServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->afterResolving(CopilotSkillRegistry::class, function (CopilotSkillRegistry $registry): void {
            $registry->register($this->app->make(CustomersCopilotSkill::class));
        });

        $this->app->afterResolving(CopilotReadToolRegistry::class, function (CopilotReadToolRegistry $registry): void {
            $registry->register($this->app->make(GetTopCustomersTool::class));
            $registry->register($this->app->make(GetCustomerProfile360Tool::class));
            $registry->register($this->app->make(GetDebtorsAndOverdueTool::class));
        });
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Customers';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'customers';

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
     * Each one is registered as "module:customers:{key}".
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
