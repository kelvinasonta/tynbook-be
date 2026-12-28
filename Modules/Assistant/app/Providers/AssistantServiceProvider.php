<?php

namespace Modules\Assistant\Providers;

use Modules\Assistant\Services\AiGatewayService;
use Modules\Assistant\Services\CopilotIntentRouter;
use Modules\Assistant\Services\CopilotOrchestratorService;
use Modules\Shared\Contracts\AiTranscriptionContract;
use Modules\Shared\Contracts\CopilotOrchestratorContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

class AssistantServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(CopilotIntentRouter::class);
        $this->app->bind(CopilotOrchestratorContract::class, CopilotOrchestratorService::class);
        $this->app->bind(AiTranscriptionContract::class, AiGatewayService::class);
    }
    /**
     * The name of the module.
     */
    protected string $name = 'Assistant';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'assistant';

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        RouteServiceProvider::class,
    ];
}
