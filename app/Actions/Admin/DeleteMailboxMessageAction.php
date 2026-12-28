<?php

namespace App\Actions\Admin;

use App\Services\Admin\AdminMailboxService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteMailboxMessageAction
{
    public function __construct(
        private readonly AdminMailboxService $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function execute(User $admin, array $config, string $folder, int $uid, ?string $ipAddress = null): void
    {
        $this->mailbox->makeImapClient($config)->deleteMessage($folder, $uid);

        $this->audit->log(
            null,
            $admin,
            'admin.mailbox.delete',
            null,
            ['account_id' => $config['id'] ?? null, 'folder' => $folder, 'uid' => $uid],
            $ipAddress,
        );
    }
}
