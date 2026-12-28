<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpdateContactSubmissionData;
use App\Models\ContactSubmission;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpdateContactSubmissionAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        User $admin,
        ContactSubmission $submission,
        UpdateContactSubmissionData $data,
    ): ContactSubmission {
        $updates = [];
        if ($data->hasStatus && $data->status !== null) {
            $updates['status'] = $data->status;
        }
        if ($data->hasAdminNotes) {
            $updates['admin_notes'] = $data->adminNotes;
        }

        if ($updates !== []) {
            $submission->update($updates);
        }

        $fresh = $submission->fresh('replier:id,name,email');

        $this->audit->log(null, $admin, 'admin.contact_submission_updated', $fresh, [
            'submission_uuid' => $fresh->uuid,
            'status' => $fresh->status,
        ], $data->ipAddress);

        return $fresh;
    }
}
