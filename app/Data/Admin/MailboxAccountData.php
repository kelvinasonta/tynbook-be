<?php

namespace App\Data\Admin;

use Illuminate\Foundation\Http\FormRequest;

readonly class MailboxAccountData
{
    public function __construct(
        public ?string $accountId,
        public ?string $label,
        public string $fromName,
        public string $fromAddress,
        public string $imapHost,
        public int $imapPort,
        public string $imapEncryption,
        public string $imapUsername,
        public ?string $imapPassword,
        public string $smtpHost,
        public int $smtpPort,
        public string $smtpEncryption,
        public string $smtpUsername,
        public ?string $smtpPassword,
        public bool $hasIsDefault,
        public bool $isDefault,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(FormRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            accountId: is_string($request->input('account_id')) ? $request->input('account_id') : null,
            label: isset($validated['label']) ? trim((string) $validated['label']) : null,
            fromName: trim((string) $validated['from_name']),
            fromAddress: trim((string) $validated['from_address']),
            imapHost: trim((string) $validated['imap_host']),
            imapPort: (int) $validated['imap_port'],
            imapEncryption: (string) $validated['imap_encryption'],
            imapUsername: trim((string) $validated['imap_username']),
            imapPassword: ! empty($validated['imap_password']) ? (string) $validated['imap_password'] : null,
            smtpHost: trim((string) $validated['smtp_host']),
            smtpPort: (int) $validated['smtp_port'],
            smtpEncryption: (string) $validated['smtp_encryption'],
            smtpUsername: trim((string) $validated['smtp_username']),
            smtpPassword: ! empty($validated['smtp_password']) ? (string) $validated['smtp_password'] : null,
            hasIsDefault: array_key_exists('is_default', $validated),
            isDefault: (bool) ($validated['is_default'] ?? false),
            ipAddress: $request->ip(),
        );
    }
}
