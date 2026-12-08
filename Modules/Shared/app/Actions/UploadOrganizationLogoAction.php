<?php

namespace Modules\Shared\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Illuminate\Http\UploadedFile;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\ImageUploadService;

class UploadOrganizationLogoAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ImageUploadService $images,
    ) {}

    public function execute(Business $organization, User $actor, UploadedFile $logo, ?string $ip): Business
    {
        $path = $this->images->store($logo, "organization-logos/{$organization->id}", null, $organization->logo_path);
        $organization->forceFill(['logo_path' => $path])->save();
        $organization->touch();

        $fresh = $organization->fresh();

        $this->audit->log($fresh, $actor, 'organization.logo_updated', $fresh, [
            'logo_path' => $path,
        ], $ip);

        return $fresh;
    }
}
