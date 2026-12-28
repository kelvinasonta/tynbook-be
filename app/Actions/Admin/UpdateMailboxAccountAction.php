<?php

namespace App\Actions\Admin;

use App\Data\Admin\MailboxAccountData;
use App\Services\Admin\AdminMailboxService;
use Illuminate\Support\Facades\Crypt;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UpdateMailboxAccountAction
{
    public function __construct(
        private readonly AdminMailboxService $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{account: array<string, mixed>, accounts: list<array<string, mixed>>}
     */
    public function execute(User $admin, string $accountId, MailboxAccountData $data): array
    {
        $this->mailbox->assertSafeMailHost($data->imapHost, 'imap_host');
        $this->mailbox->assertSafeMailHost($data->smtpHost, 'smtp_host');

        $accounts = $this->mailbox->loadAccounts();
        $foundIndex = null;
        foreach ($accounts as $idx => $acc) {
            if (($acc['id'] ?? '') === $accountId) {
                $foundIndex = $idx;
                break;
            }
        }

        if ($foundIndex === null) {
            throw new NotFoundHttpException('Mailbox account not found.');
        }

        $existing = $accounts[$foundIndex];
        $isDefault = $data->hasIsDefault
            ? $data->isDefault
            : (bool) ($existing['is_default'] ?? false);

        if ($isDefault) {
            $accounts = array_map(fn (array $a) => [...$a, 'is_default' => false], $accounts);
        }

        $updated = [
            'id' => $accountId,
            'label' => $data->label !== null && $data->label !== '' ? $data->label : $data->fromName,
            'from_name' => $data->fromName,
            'from_address' => $data->fromAddress,
            'imap_host' => $data->imapHost,
            'imap_port' => $data->imapPort,
            'imap_encryption' => $data->imapEncryption,
            'imap_username' => $data->imapUsername,
            'imap_password_enc' => $data->imapPassword !== null
                ? Crypt::encryptString($data->imapPassword)
                : ($existing['imap_password_enc'] ?? null),
            'smtp_host' => $data->smtpHost,
            'smtp_port' => $data->smtpPort,
            'smtp_encryption' => $data->smtpEncryption,
            'smtp_username' => $data->smtpUsername,
            'smtp_password_enc' => $data->smtpPassword !== null
                ? Crypt::encryptString($data->smtpPassword)
                : ($existing['smtp_password_enc'] ?? null),
            'is_default' => $isDefault,
        ];

        $accounts[$foundIndex] = $updated;
        $setting = $this->mailbox->saveAccounts($accounts, $admin->id);

        $this->audit->log(
            null,
            $admin,
            'admin.mailbox.account_updated',
            $setting,
            ['account_id' => $accountId, 'from_address' => $updated['from_address']],
            $data->ipAddress,
        );

        return [
            'account' => $this->mailbox->maskAccount($updated),
            'accounts' => array_map(fn (array $acc) => $this->mailbox->maskAccount($acc), $accounts),
        ];
    }
}
