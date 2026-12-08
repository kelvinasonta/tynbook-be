<?php

namespace Modules\Shared\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\ImageUploadService;

class DeleteOrganizationLogoAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ImageUploadService $images,
    ) {}

    public function execute(Business $organization, User $actor, ?string $ip): Business
    {
        $this->images->delete($organization->logo_path);

        $organization->forceFill(['logo_path' => null])->save();
        $fresh = $organization->fresh();

        $this->audit->log($fresh, $actor, 'organization.logo_removed', $fresh, [], $ip);

        return $fresh;
    }
}
