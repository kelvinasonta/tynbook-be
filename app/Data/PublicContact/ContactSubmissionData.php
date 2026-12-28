<?php

namespace App\Data\PublicContact;

use App\Http\Requests\PublicContact\StoreContactSubmissionRequest;
use Illuminate\Support\Str;

readonly class ContactSubmissionData
{
    public function __construct(
        public string $name,
        public string $email,
        public ?string $companyName,
        public ?string $phone,
        public string $topic,
        public string $subject,
        public string $message,
        public bool $isHoneypotTriggered,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
    ) {}

    public static function fromRequest(StoreContactSubmissionRequest $request): self
    {
        $v = $request->validated();
        $honeypot = trim((string) ($v['website'] ?? ''));

        return new self(
            name: trim((string) $v['name']),
            email: strtolower(trim((string) $v['email'])),
            companyName: isset($v['company_name']) && trim((string) $v['company_name']) !== '' ? trim((string) $v['company_name']) : null,
            phone: isset($v['phone']) && trim((string) $v['phone']) !== '' ? trim((string) $v['phone']) : null,
            topic: (string) ($v['topic'] ?? 'general'),
            subject: trim((string) $v['subject']),
            message: trim((string) $v['message']),
            isHoneypotTriggered: $honeypot !== '',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent() ? Str::limit((string) $request->userAgent(), 512, '') : null,
        );
    }
}
