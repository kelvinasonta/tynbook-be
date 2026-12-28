<?php

namespace App\Services\Admin;

use App\Services\AdminImapClient;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;

class AdminMailboxService
{
    public const ACCOUNTS_KEY = 'company_mailboxes';
    public const LEGACY_KEY = 'company_mailbox';

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadAccounts(): array
    {
        $row = PlatformSetting::where('key', self::ACCOUNTS_KEY)->first();
        if ($row && is_array($row->value)) {
            return array_values(array_filter($row->value, 'is_array'));
        }

        // Fallback/migrate legacy single mailbox setting if present
        $legacy = PlatformSetting::where('key', self::LEGACY_KEY)->first();
        if ($legacy && is_array($legacy->value) && ! empty($legacy->value['from_address'])) {
            $migrated = [
                'id' => Str::uuid()->toString(),
                'label' => (string) ($legacy->value['from_name'] ?? 'Primary Mailbox'),
                'is_default' => true,
                ...$legacy->value,
            ];

            return [$migrated];
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMaskedAccounts(): array
    {
        return array_map(fn (array $acc) => $this->maskAccount($acc), $this->loadAccounts());
    }

    /**
     * @param  array<int, array<string, mixed>>  $accounts
     */
    public function saveAccounts(array $accounts, int $adminId): PlatformSetting
    {
        return PlatformSetting::updateOrCreate(
            ['key' => self::ACCOUNTS_KEY],
            [
                'value' => array_values($accounts),
                'updated_by' => $adminId,
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveAccount(?string $accountId): ?array
    {
        $accounts = $this->loadAccounts();
        if ($accounts === []) {
            return null;
        }
        if ($accountId !== null && $accountId !== '') {
            foreach ($accounts as $acc) {
                if (($acc['id'] ?? '') === $accountId) {
                    return $acc;
                }
            }
        }
        foreach ($accounts as $acc) {
            if (! empty($acc['is_default'])) {
                return $acc;
            }
        }

        return $accounts[0];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function isConfigured(array $config): bool
    {
        return ! empty($config['imap_host'])
            && ! empty($config['imap_username'])
            && ! empty($config['imap_password_enc'])
            && ! empty($config['smtp_host'])
            && ! empty($config['smtp_username'])
            && ! empty($config['smtp_password_enc'])
            && ! empty($config['from_address']);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function maskAccount(array $config): array
    {
        return [
            'id' => (string) ($config['id'] ?? ''),
            'label' => (string) ($config['label'] ?? ($config['from_name'] ?? 'Company Mailbox')),
            'is_default' => (bool) ($config['is_default'] ?? false),
            'configured' => $this->isConfigured($config),
            'from_name' => (string) ($config['from_name'] ?? PlatformBrand::name().' Support'),
            'from_address' => (string) ($config['from_address'] ?? ''),
            'imap_host' => (string) ($config['imap_host'] ?? ''),
            'imap_port' => (int) ($config['imap_port'] ?? 993),
            'imap_encryption' => (string) ($config['imap_encryption'] ?? 'ssl'),
            'imap_username' => (string) ($config['imap_username'] ?? ''),
            'has_imap_password' => ! empty($config['imap_password_enc']),
            'smtp_host' => (string) ($config['smtp_host'] ?? ''),
            'smtp_port' => (int) ($config['smtp_port'] ?? 465),
            'smtp_encryption' => (string) ($config['smtp_encryption'] ?? 'ssl'),
            'smtp_username' => (string) ($config['smtp_username'] ?? ''),
            'has_smtp_password' => ! empty($config['smtp_password_enc']),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function makeImapClient(array $config): AdminImapClient
    {
        $host = (string) $config['imap_host'];
        $this->assertSafeMailHost($host, 'imap_host');

        return new AdminImapClient(
            $host,
            (int) ($config['imap_port'] ?? 993),
            (string) ($config['imap_encryption'] ?? 'ssl'),
            (string) $config['imap_username'],
            $this->decryptSecret($config['imap_password_enc'] ?? null),
        );
    }

    public function assertSafeMailHost(string $host, string $field): void
    {
        $normalized = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($normalized === '' || preg_match('/[\s\r\n\0]/', $normalized) === 1) {
            throw ValidationException::withMessages([
                $field => ['Invalid mail host.'],
            ]);
        }

        if ($normalized === 'localhost'
            || str_ends_with($normalized, '.localhost')
            || str_ends_with($normalized, '.local')
            || str_ends_with($normalized, '.internal')) {
            throw ValidationException::withMessages([
                $field => ['Loopback and private local mail hosts are not allowed.'],
            ]);
        }

        if (filter_var($normalized, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw ValidationException::withMessages([
                    $field => ['Private, loopback, and link-local IP addresses are not allowed.'],
                ]);
            }

            return;
        }

        $resolvedIps = @gethostbynamel($normalized);
        if (is_array($resolvedIps)) {
            foreach ($resolvedIps as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw ValidationException::withMessages([
                        $field => ['Mail host resolves to a restricted private or loopback IP address.'],
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function testConnection(array $config): array
    {
        $imapResult = $this->makeImapClient($config)->testConnection();

        return [
            'ok' => true,
            'message' => 'IMAP connection succeeded.',
            'folders' => $imapResult['folders'] ?? ['INBOX'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function fetchMessages(array $config, string $folder, int $page, int $limit, string $search): array
    {
        $imap = $this->makeImapClient($config);
        $folders = $imap->listFolders();
        $result = $imap->fetchMessages($folder, $page, $limit, $search);

        return [
            'configured' => true,
            'account_id' => $config['id'] ?? null,
            'folder' => $folder,
            'folders' => $folders,
            'messages' => $result['messages'],
            'total' => $result['total'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    public function fetchMessage(array $config, string $folder, int $uid): ?array
    {
        return $this->makeImapClient($config)->fetchMessage($folder, $uid);
    }

    private function decryptSecret(?string $encrypted): string
    {
        if (! $encrypted) {
            return '';
        }

        return Crypt::decryptString($encrypted);
    }
}
