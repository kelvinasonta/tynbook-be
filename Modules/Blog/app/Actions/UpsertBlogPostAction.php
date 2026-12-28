<?php

namespace Modules\Blog\Actions;

use App\Services\Seo\SeoMetaService;
use Modules\Auth\Models\User;
use Modules\Blog\Data\BlogPostData;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Services\BlogService;
use Modules\Shared\Services\AuditLogger;

class UpsertBlogPostAction
{
    public function __construct(
        private readonly BlogService $blogService,
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, BlogPostData $data, ?BlogPost $existing = null, ?string $ipAddress = null): BlogPost
    {
        $payload = [
            'title' => $data->title,
            'slug' => $data->slug,
            'excerpt' => $data->excerpt,
            'content' => $data->content,
            'category' => $data->category,
            'author_name' => $data->authorName,
            'reading_time_minutes' => $data->readingTimeMinutes,
            'cover_image_url' => $data->coverImageUrl,
            'meta_title' => $data->metaTitle,
            'meta_description' => $data->metaDescription,
            'meta_keywords' => $data->metaKeywords,
            'is_published' => $data->isPublished,
            'published_at' => $data->isPublished
                ? ($existing?->published_at ?? $data->publishedAt ?? now())
                : $data->publishedAt,
            'updated_by' => $admin->id,
        ];

        if ($existing) {
            $existing->update($payload);
            $post = $existing->fresh();
        } else {
            $post = BlogPost::create($payload);
        }

        $this->blogService->forgetCache();
        $this->seoMeta->forgetCache();

        $this->audit->log(null, $admin, 'admin.blog_post_saved', $post, [
            'slug' => $post->slug,
            'is_published' => $post->is_published,
        ], $ipAddress);

        return $post;
    }
}
