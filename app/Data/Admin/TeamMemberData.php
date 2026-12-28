<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpsertTeamMemberRequest;

readonly class TeamMemberData
{
    public function __construct(
        public string $name,
        public string $role,
        public string $bio,
        public ?string $imageUrl,
        public int $sortOrder,
        public bool $isActive,
    ) {}

    public static function fromRequest(UpsertTeamMemberRequest $request): self
    {
        $v = $request->validated();

        return new self(
            name: trim((string) $v['name']),
            role: trim((string) $v['role']),
            bio: trim((string) $v['bio']),
            imageUrl: filled($v['image_url'] ?? null) ? trim((string) $v['image_url']) : null,
            sortOrder: (int) ($v['sort_order'] ?? 0),
            isActive: (bool) ($v['is_active'] ?? true),
        );
    }
}
