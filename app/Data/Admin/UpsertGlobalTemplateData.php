<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpsertGlobalTemplateRequest;

readonly class UpsertGlobalTemplateData
{
    public function __construct(
        public string $slug,
        public string $name,
        public string $channel,
        public string $eventKey,
        public ?string $subject,
        public string $body,
        public bool $isActive,
    ) {}

    public static function fromRequest(UpsertGlobalTemplateRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            slug: (string) $validated['slug'],
            name: (string) $validated['name'],
            channel: (string) $validated['channel'],
            eventKey: (string) $validated['event_key'],
            subject: $validated['subject'] ?? null,
            body: (string) $validated['body'],
            isActive: (bool) ($validated['is_active'] ?? true),
        );
    }
}
