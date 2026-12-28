<?php

namespace Modules\Blog\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Modules\Blog\Models\BlogPost;
use Modules\Shared\Services\PlatformBrand;

class BlogService
{
    public const CACHE_KEY = 'platform:blog_posts:published:v1';

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function estimateReadingMinutes(string $content): int
    {
        $words = str_word_count(strip_tags($content));

        return max(1, min(45, (int) ceil($words / 200)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function publishedPosts(string $category = '', string $search = ''): array
    {
        $posts = $this->cachedPublishedPosts();

        $catFilter = strtolower(trim($category));
        $searchFilter = strtolower(trim($search));

        if (($catFilter === '' || $catFilter === 'all') && $searchFilter === '') {
            return $posts;
        }

        return array_values(array_filter($posts, static function (array $post) use ($catFilter, $searchFilter): bool {
            if ($catFilter !== '' && $catFilter !== 'all' && strtolower((string) ($post['category'] ?? '')) !== $catFilter) {
                return false;
            }
            if ($searchFilter !== '') {
                $haystack = strtolower(
                    ($post['title'] ?? '').' '.($post['excerpt'] ?? '').' '.($post['category'] ?? '').' '.implode(' ', $post['meta_keywords'] ?? [])
                );
                if (! str_contains($haystack, $searchFilter)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPublishedBySlug(string $slug): ?array
    {
        $normalized = BlogPost::normalizeSlug($slug);
        foreach ($this->cachedPublishedPosts() as $post) {
            if (($post['slug'] ?? '') === $normalized) {
                return $post;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function adminList(string $search = '', string $status = ''): array
    {
        if (! Schema::hasTable('blog_posts')) {
            return [];
        }

        $q = BlogPost::query()->orderByDesc('published_at')->orderByDesc('id');

        if ($status === 'published') {
            $q->where('is_published', true);
        } elseif ($status === 'draft') {
            $q->where('is_published', false);
        }

        $search = trim($search);
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $q->where(function ($sub) use ($escaped): void {
                $sub->where('title', 'like', "%{$escaped}%")
                    ->orWhere('slug', 'like', "%{$escaped}%")
                    ->orWhere('category', 'like', "%{$escaped}%")
                    ->orWhere('excerpt', 'like', "%{$escaped}%");
            });
        }

        return $q->get()->map(fn (BlogPost $post): array => $post->toArray())->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cachedPublishedPosts(): array
    {
        if (! Schema::hasTable('blog_posts')) {
            return [];
        }

        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            $brandName = PlatformBrand::name();

            return BlogPost::query()
                ->where('is_published', true)
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->get()
                ->map(static function (BlogPost $post) use ($brandName): array {
                    $arr = $post->toArray();
                    $arr['title'] = str_replace('{{site_name}}', $brandName, (string) $post->title);
                    $arr['excerpt'] = str_replace('{{site_name}}', $brandName, (string) $post->excerpt);
                    $arr['content'] = str_replace('{{site_name}}', $brandName, (string) $post->content);
                    $arr['meta_title'] = str_replace(
                        '{{site_name}}',
                        $brandName,
                        (string) ($post->meta_title ?: "{$arr['title']} — {$brandName}"),
                    );
                    $arr['meta_description'] = str_replace(
                        '{{site_name}}',
                        $brandName,
                        (string) ($post->meta_description ?: $arr['excerpt']),
                    );

                    return $arr;
                })
                ->values()
                ->all();
        });
    }
}
