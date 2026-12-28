<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\ReplyContactSubmissionRequest;

readonly class ReplyContactSubmissionData
{
    public function __construct(
        public ?string $subject,
        public string $body,
        public ?string $accountId,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(ReplyContactSubmissionRequest $request): self
    {
        $v = $request->validated();

        return new self(
            subject: isset($v['subject']) && trim((string) $v['subject']) !== '' ? trim((string) $v['subject']) : null,
            body: trim((string) $v['body']),
            accountId: isset($v['account_id']) && trim((string) $v['account_id']) !== '' ? trim((string) $v['account_id']) : null,
            ipAddress: $request->ip(),
        );
    }
}
