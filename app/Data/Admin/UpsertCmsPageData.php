<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpsertCmsPageRequest;

readonly class UpsertCmsPageData
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public string $slug,
        public string $title,
        public ?string $subtitle,
        public string $content,
        public ?array $metadata,
        public bool $isPublished,
    ) {}

    public static function fromRequest(UpsertCmsPageRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            slug: (string) $validated['slug'],
            title: (string) $validated['title'],
            subtitle: $validated['subtitle'] ?? null,
            content: (string) $validated['content'],
            metadata: isset($validated['metadata']) && is_array($validated['metadata']) ? $validated['metadata'] : null,
            isPublished: (bool) ($validated['is_published'] ?? true),
        );
    }
}
