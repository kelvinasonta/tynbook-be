<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Services\TeamService;

class RemoveMemberAction
{
    public function __construct(
        private readonly TeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, User $actor, User $target, ?string $ip): void
    {
        if ($target->id === $business->owner_id) {
            abort(403, 'Cannot remove the business owner.');
        }

        if ($target->id === $actor->id) {
            abort(403, 'You cannot remove yourself.');
        }

        abort_if(! $business->users()->where('users.id', $target->id)->exists(), 404, 'Member not found.');
        $this->teamService->guardMemberHierarchy($actor, $target, $business);

        $business->users()->detach($target->id);

        if ($target->active_business_id === $business->id) {
            $fallbackOrgId = $target->businesses()
                ->wherePivot('status', '!=', 'suspended')
                ->orderBy('businesses.id')
                ->value('businesses.id');
            $target->forceFill(['active_business_id' => $fallbackOrgId])->save();
        }

        $this->audit->log($business, $actor, 'team.member_removed', $target, [
            'email' => $target->email,
        ], $ip);

        \Modules\Workspace\Events\TeamMemberUpdatedEvent::dispatch(
            $business,
            $actor,
            $target,
            'Your workspace membership was removed',
            true,
        );
    }
}
