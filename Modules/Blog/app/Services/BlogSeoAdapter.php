<?php

namespace Modules\Blog\Services;

use Carbon\Carbon;
use Modules\Shared\Contracts\PublicBlogMetaContract;
use Modules\Shared\Services\PlatformBrand;

class BlogSeoAdapter implements PublicBlogMetaContract
{
    public function __construct(
        private readonly BlogService $blogService,
    ) {}

    public function resolvePostMeta(string $slug, string $baseUrl): ?array
    {
        $post = $this->blogService->findPublishedBySlug($slug);
        if ($post === null) {
            return null;
        }

        $brand = PlatformBrand::get();
        $siteName = $brand['site_name'];
        $cleanBase = rtrim($baseUrl, '/');
        $routeKey = "/blog/{$post['slug']}";
        $canonical = "{$cleanBase}{$routeKey}";

        $rawImage = trim((string) ($post['cover_image_url'] ?? ''));
        $ogImage = $rawImage !== ''
            ? (str_starts_with($rawImage, '/') ? "{$cleanBase}{$rawImage}" : $rawImage)
            : "{$cleanBase}{$brand['mark_url']}";

        return [
            'route_key' => $routeKey,
            'page_label' => (string) $post['title'],
            'meta_title' => (string) $post['meta_title'],
            'meta_description' => (string) $post['meta_description'],
            'meta_keywords' => is_array($post['meta_keywords'] ?? null) ? $post['meta_keywords'] : [],
            'canonical_url' => $canonical,
            'og_title' => (string) $post['meta_title'],
            'og_description' => (string) $post['meta_description'],
            'og_image_url' => $ogImage,
            'og_type' => 'article',
            'twitter_card' => 'summary_large_image',
            'robots' => 'index, follow',
            'structured_data_json' => [
                '@context' => 'https://schema.org',
                '@type' => 'BlogPosting',
                'headline' => (string) $post['title'],
                'description' => (string) $post['excerpt'],
                'author' => [
                    '@type' => 'Person',
                    'name' => (string) ($post['author_name'] ?? 'Editorial Team'),
                ],
                'publisher' => [
                    '@type' => 'Organization',
                    'name' => $siteName,
                ],
                'datePublished' => (string) ($post['published_at'] ?? $post['created_at'] ?? now()->toAtomString()),
                'dateModified' => (string) ($post['updated_at'] ?? now()->toAtomString()),
                'mainEntityOfPage' => $canonical,
            ],
        ];
    }

    public function sitemapEntries(string $baseUrl): array
    {
        $cleanBase = rtrim($baseUrl, '/');
        $entries = [];

        foreach ($this->blogService->publishedPosts() as $post) {
            $slug = (string) ($post['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $updated = $post['updated_at'] ?? $post['published_at'] ?? null;
            $lastmod = $updated ? Carbon::parse((string) $updated)->toAtomString() : now()->toAtomString();

            $entries[] = [
                'loc' => "{$cleanBase}/blog/{$slug}",
                'lastmod' => $lastmod,
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ];
        }

        return $entries;
    }
}
