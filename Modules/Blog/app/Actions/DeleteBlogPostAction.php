<?php

namespace Modules\Blog\Actions;

use App\Services\Seo\SeoMetaService;
use Modules\Auth\Models\User;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Services\BlogService;
use Modules\Shared\Services\AuditLogger;

class DeleteBlogPostAction
{
    public function __construct(
        private readonly BlogService $blogService,
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, BlogPost $post, ?string $ipAddress = null): void
    {
        $slug = $post->slug;
        $id = $post->id;

        $post->delete();

        $this->blogService->forgetCache();
        $this->seoMeta->forgetCache();

        $this->audit->log(null, $admin, 'admin.blog_post_deleted', null, [
            'blog_post_id' => $id,
            'slug' => $slug,
        ], $ipAddress);
    }
}
