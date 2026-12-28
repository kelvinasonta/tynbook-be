<?php

namespace Modules\Workspace\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Modules\Workspace\Console\Commands\SendMorningLedgerDigestCommand;
use Modules\Workspace\Copilot\WorkspaceAssistantCopilotSkill;
use Nwidart\Modules\Support\ModuleServiceProvider;

class WorkspaceServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->afterResolving(CopilotSkillRegistry::class, function (CopilotSkillRegistry $registry): void {
            $registry->register($this->app->make(WorkspaceAssistantCopilotSkill::class));
        });
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Workspace';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'workspace';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        SendMorningLedgerDigestCommand::class,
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
     * Each one is registered as "module:workspace:{key}".
     *
     * @var array<string, class-string|array{0: class-string, 1?: array<string, mixed>}>
     */
    // protected array $healthIndicators = [];

    /**
     * Define module schedules.
     * 
     * @param $schedule
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('workspace:morning-ledger-digest')->dailyAt('08:00');
    }
}
