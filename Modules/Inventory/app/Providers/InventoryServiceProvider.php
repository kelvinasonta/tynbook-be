<?php

namespace Modules\Inventory\Providers;

use Modules\Inventory\Copilot\Tools\GetInventoryAlertsTool;
use Modules\Inventory\Services\InventoryCostingService;
use Modules\Shared\Contracts\InventoryCostingContract;
use Modules\Shared\Copilot\CopilotReadToolRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;

class InventoryServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->bind(InventoryCostingContract::class, InventoryCostingService::class);
        $this->app->afterResolving(CopilotReadToolRegistry::class, function (CopilotReadToolRegistry $registry): void {
            $registry->register($this->app->make(GetInventoryAlertsTool::class));
        });
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Inventory';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'inventory';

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
     * Each one is registered as "module:inventory:{key}".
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
