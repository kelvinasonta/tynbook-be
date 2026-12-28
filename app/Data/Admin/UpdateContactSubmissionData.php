<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpdateContactSubmissionRequest;

readonly class UpdateContactSubmissionData
{
    public function __construct(
        public bool $hasStatus,
        public ?string $status,
        public bool $hasAdminNotes,
        public ?string $adminNotes,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(UpdateContactSubmissionRequest $request): self
    {
        $v = $request->validated();

        return new self(
            hasStatus: array_key_exists('status', $v),
            status: isset($v['status']) ? (string) $v['status'] : null,
            hasAdminNotes: array_key_exists('admin_notes', $v),
            adminNotes: array_key_exists('admin_notes', $v) ? ($v['admin_notes'] !== null ? trim((string) $v['admin_notes']) : null) : null,
            ipAddress: $request->ip(),
        );
    }
}
