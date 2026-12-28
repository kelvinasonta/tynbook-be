<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\StoreAnnouncementRequest;

readonly class StoreAnnouncementData
{
    public function __construct(
        public string $title,
        public string $body,
        public string $audience,
        public string $severity,
        public bool $isActive,
        public mixed $publishedAt,
        public mixed $expiresAt,
    ) {}

    public static function fromRequest(StoreAnnouncementRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            title: (string) $validated['title'],
            body: (string) $validated['body'],
            audience: (string) ($validated['audience'] ?? 'all'),
            severity: (string) ($validated['severity'] ?? 'info'),
            isActive: (bool) ($validated['is_active'] ?? true),
            publishedAt: $validated['published_at'] ?? now(),
            expiresAt: $validated['expires_at'] ?? null,
        );
    }
}
