<?php

namespace App\Actions\Admin;

use App\Data\Admin\MailboxAccountData;
use App\Services\Admin\AdminMailboxService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class CreateMailboxAccountAction
{
    public function __construct(
        private readonly AdminMailboxService $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{account: array<string, mixed>, accounts: list<array<string, mixed>>}
     */
    public function execute(User $admin, MailboxAccountData $data): array
    {
        $this->mailbox->assertSafeMailHost($data->imapHost, 'imap_host');
        $this->mailbox->assertSafeMailHost($data->smtpHost, 'smtp_host');

        $accounts = $this->mailbox->loadAccounts();
        $isDefault = $data->hasIsDefault ? $data->isDefault : empty($accounts);

        if ($isDefault) {
            $accounts = array_map(fn (array $a) => [...$a, 'is_default' => false], $accounts);
        }

        $newAccount = [
            'id' => Str::uuid()->toString(),
            'label' => $data->label !== null && $data->label !== '' ? $data->label : $data->fromName,
            'from_name' => $data->fromName,
            'from_address' => $data->fromAddress,
            'imap_host' => $data->imapHost,
            'imap_port' => $data->imapPort,
            'imap_encryption' => $data->imapEncryption,
            'imap_username' => $data->imapUsername,
            'imap_password_enc' => Crypt::encryptString((string) $data->imapPassword),
            'smtp_host' => $data->smtpHost,
            'smtp_port' => $data->smtpPort,
            'smtp_encryption' => $data->smtpEncryption,
            'smtp_username' => $data->smtpUsername,
            'smtp_password_enc' => Crypt::encryptString((string) $data->smtpPassword),
            'is_default' => $isDefault,
        ];

        $accounts[] = $newAccount;
        $setting = $this->mailbox->saveAccounts($accounts, $admin->id);

        $this->audit->log(
            null,
            $admin,
            'admin.mailbox.account_created',
            $setting,
            ['account_id' => $newAccount['id'], 'from_address' => $newAccount['from_address']],
            $data->ipAddress,
        );

        return [
            'account' => $this->mailbox->maskAccount($newAccount),
            'accounts' => array_map(fn (array $acc) => $this->mailbox->maskAccount($acc), $accounts),
        ];
    }
}
