<?php

namespace App\Actions\Admin;

use App\Models\ContactSubmission;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteContactSubmissionAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, ContactSubmission $submission, ?string $ipAddress = null): void
    {
        $uuid = $submission->uuid;
        $submission->delete();

        $this->audit->log(null, $admin, 'admin.contact_submission_deleted', null, [
            'submission_uuid' => $uuid,
        ], $ipAddress);
    }
}
