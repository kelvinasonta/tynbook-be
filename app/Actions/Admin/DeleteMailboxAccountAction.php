<?php

namespace App\Actions\Admin;

use App\Services\Admin\AdminMailboxService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DeleteMailboxAccountAction
{
    public function __construct(
        private readonly AdminMailboxService $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function execute(User $admin, string $accountId, ?string $ipAddress = null): array
    {
        $accounts = $this->mailbox->loadAccounts();
        $filtered = array_values(array_filter(
            $accounts,
            fn (array $acc) => ($acc['id'] ?? '') !== $accountId,
        ));

        if (count($filtered) === count($accounts)) {
            throw new NotFoundHttpException('Mailbox account not found.');
        }

        if ($filtered !== [] && ! collect($filtered)->contains(fn (array $a) => ! empty($a['is_default']))) {
            $filtered[0]['is_default'] = true;
        }

        $setting = $this->mailbox->saveAccounts($filtered, $admin->id);

        $this->audit->log(
            null,
            $admin,
            'admin.mailbox.account_deleted',
            $setting,
            ['account_id' => $accountId],
            $ipAddress,
        );

        return array_map(fn (array $acc) => $this->mailbox->maskAccount($acc), $filtered);
    }
}
