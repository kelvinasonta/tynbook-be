<?php

namespace App\Actions\Admin;

use App\Data\Admin\TeamMemberData;
use App\Models\TeamMember;
use App\Services\PublicTeamService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpsertTeamMemberAction
{
    public function __construct(
        private readonly PublicTeamService $teamService,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, TeamMemberData $data, ?TeamMember $existing = null, ?string $ipAddress = null): TeamMember
    {
        $payload = [
            'name' => $data->name,
            'role' => $data->role,
            'bio' => $data->bio,
            'sort_order' => $data->sortOrder,
            'is_active' => $data->isActive,
            'updated_by' => $admin->id,
        ];

        if ($data->imageUrl !== null) {
            $payload['image_url'] = $data->imageUrl;
            // Clear uploaded path only if admin replaced with a non-photo-stream URL
            if (! str_starts_with($data->imageUrl, '/api/public/team/photos/')) {
                $payload['image_path'] = null;
            }
        } elseif ($existing === null) {
            $payload['image_url'] = '/images/team-ceo.jpg';
        }

        if ($existing) {
            $existing->update($payload);
            $member = $existing->fresh();
        } else {
            $member = TeamMember::create($payload);
        }

        $this->teamService->forgetCache();

        $this->audit->log(null, $admin, 'admin.team_member_saved', $member, [
            'name' => $member->name,
            'is_active' => $member->is_active,
        ], $ipAddress);

        return $member;
    }
}
