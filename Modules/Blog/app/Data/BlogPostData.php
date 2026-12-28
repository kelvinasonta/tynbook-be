<?php

namespace Modules\Blog\Data;

use Carbon\Carbon;
use Modules\Blog\Http\Requests\UpsertBlogPostRequest;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Services\BlogService;

readonly class BlogPostData
{
    /**
     * @param  list<string>  $metaKeywords
     */
    public function __construct(
        public string $title,
        public string $slug,
        public string $excerpt,
        public string $content,
        public string $category,
        public string $authorName,
        public int $readingTimeMinutes,
        public ?string $coverImageUrl,
        public ?string $metaTitle,
        public ?string $metaDescription,
        public array $metaKeywords,
        public bool $isPublished,
        public ?Carbon $publishedAt,
    ) {}

    public static function fromRequest(UpsertBlogPostRequest $request): self
    {
        $v = $request->validated();
        $content = (string) $v['content'];
        $isPublished = (bool) ($v['is_published'] ?? false);

        return new self(
            title: trim((string) $v['title']),
            slug: BlogPost::normalizeSlug((string) $v['slug']),
            excerpt: trim((string) $v['excerpt']),
            content: $content,
            category: trim((string) ($v['category'] ?? '')) ?: 'Tax & Compliance',
            authorName: trim((string) ($v['author_name'] ?? '')) ?: 'Editorial Team',
            readingTimeMinutes: (int) ($v['reading_time_minutes'] ?? BlogService::estimateReadingMinutes($content)),
            coverImageUrl: filled($v['cover_image_url'] ?? null) ? trim((string) $v['cover_image_url']) : null,
            metaTitle: filled($v['meta_title'] ?? null) ? trim((string) $v['meta_title']) : null,
            metaDescription: filled($v['meta_description'] ?? null) ? trim((string) $v['meta_description']) : null,
            metaKeywords: array_values(array_map('strval', $v['meta_keywords'] ?? [])),
            isPublished: $isPublished,
            publishedAt: filled($v['published_at'] ?? null)
                ? Carbon::parse((string) $v['published_at'])
                : ($isPublished ? now() : null),
        );
    }
}
