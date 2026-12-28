<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;

class CompleteOnboardingAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly InAppNotificationService $notifications,
    ) {}

    public function execute(Business $business, User $actor, ?string $ip): Business
    {
        $wasAlreadyCompleted = $business->onboarding_completed_at !== null;

        $business->forceFill([
            'onboarding_completed_at' => $business->onboarding_completed_at ?? now(),
            'onboarding_dismissed_at' => null,
            'onboarding_step' => 9,
        ])->save();

        $fresh = $business->fresh();

        $this->audit->log($fresh, $actor, 'onboarding.completed', $fresh, [
            'currency' => $fresh->currency,
            'recompleted' => $wasAlreadyCompleted,
        ], $ip);

        if (! $wasAlreadyCompleted) {
            $this->notifications->notify(
                business: $fresh,
                type: 'onboarding.completed',
                title: 'Workspace setup complete',
                body: "{$fresh->name} is ready for invoicing and Business OS operations.",
                userId: $actor->id,
                actorId: $actor->id,
                severity: 'success',
                actionUrl: '/',
                entityType: 'business',
                entityId: $fresh->id
            );
        }

        return $fresh;
    }
}
