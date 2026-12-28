<?php

namespace App\Actions\Admin;

use App\Data\Admin\ReplyContactSubmissionData;
use App\Jobs\SendAdminMailboxEmailJob;
use App\Mail\ContactReplyMail;
use App\Models\ContactSubmission;
use App\Services\Admin\AdminMailboxService;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class ReplyContactSubmissionAction
{
    public function __construct(
        private readonly AdminMailboxService $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{submission: ContactSubmission, delivery: string}
     */
    public function execute(
        User $admin,
        ContactSubmission $submission,
        ReplyContactSubmissionData $data,
    ): array {
        $subject = $data->subject ?? "Re: {$submission->subject}";
        $mailboxConfig = $this->mailbox->resolveAccount($data->accountId);
        $delivery = 'platform_mailer';

        if ($mailboxConfig !== null && $this->mailbox->isConfigured($mailboxConfig)) {
            $this->mailbox->assertSafeMailHost((string) $mailboxConfig['smtp_host'], 'smtp_host');
            SendAdminMailboxEmailJob::dispatch($mailboxConfig, [
                'to' => $submission->email,
                'cc' => null,
                'subject' => $subject,
                'body' => $data->body,
                'in_reply_to' => null,
            ]);
            $delivery = 'company_mailbox';
        } else {
            Mail::to($submission->email)->queue(new ContactReplyMail($submission, $subject, $data->body));
        }

        $submission->update([
            'status' => ContactSubmission::STATUS_REPLIED,
            'replied_at' => now(),
            'replied_by' => $admin->id,
        ]);

        $fresh = $submission->fresh('replier:id,name,email');

        $this->audit->log(null, $admin, 'admin.contact_submission_replied', $fresh, [
            'submission_uuid' => $fresh->uuid,
            'recipient' => $fresh->email,
            'delivery' => $delivery,
        ], $data->ipAddress);

        return [
            'submission' => $fresh,
            'delivery' => $delivery,
        ];
    }
}
