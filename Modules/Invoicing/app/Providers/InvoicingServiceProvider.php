<?php

namespace Modules\Invoicing\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Invoicing\Actions\CreateInvoiceAction;
use Modules\Invoicing\Actions\RecordPromiseToPayAction;
use Modules\Invoicing\Console\Commands\ApplyOverdueLateFeesCommand;
use Modules\Invoicing\Console\Commands\DispatchScheduledInvoicesCommand;
use Modules\Invoicing\Console\Commands\RunChasersCommand;
use Modules\Invoicing\Console\Commands\RunRecurringInvoicesCommand;
use Modules\Invoicing\Copilot\InvoicingCopilotSkill;
use Modules\Shared\Contracts\InvoiceCreatorContract;
use Modules\Shared\Contracts\PromiseToPayContract;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

class InvoicingServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->bind(InvoiceCreatorContract::class, CreateInvoiceAction::class);
        $this->app->bind(PromiseToPayContract::class, RecordPromiseToPayAction::class);

        $this->app->afterResolving(CopilotSkillRegistry::class, function (CopilotSkillRegistry $registry): void {
            $registry->register($this->app->make(InvoicingCopilotSkill::class));
        });
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Invoicing';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'invoicing';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        ApplyOverdueLateFeesCommand::class,
        DispatchScheduledInvoicesCommand::class,
        RunChasersCommand::class,
        RunRecurringInvoicesCommand::class,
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
     * Each one is registered as "module:invoicing:{key}".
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
