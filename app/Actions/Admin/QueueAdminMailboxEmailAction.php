<?php

namespace App\Actions\Admin;

use App\Data\Admin\SendAdminMailboxEmailData;
use App\Jobs\SendAdminMailboxEmailJob;
use App\Services\Admin\AdminMailboxService;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class QueueAdminMailboxEmailAction
{
    public function __construct(
        private readonly AdminMailboxService $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function execute(User $admin, array $config, SendAdminMailboxEmailData $data): void
    {
        $this->mailbox->assertSafeMailHost((string) $config['smtp_host'], 'smtp_host');

        SendAdminMailboxEmailJob::dispatch($config, [
            'to' => $data->to,
            'cc' => $data->cc,
            'subject' => $data->subject,
            'body' => $data->body,
            'in_reply_to' => $data->inReplyTo,
        ]);

        $this->audit->log(
            null,
            $admin,
            'admin.mailbox.send',
            null,
            [
                'account_id' => $config['id'] ?? null,
                'from' => $config['from_address'],
                'to' => $data->to,
                'subject' => Str::limit($data->subject, 120),
            ],
            $data->ipAddress,
        );
    }
}
