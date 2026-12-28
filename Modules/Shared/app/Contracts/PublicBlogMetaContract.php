<?php

namespace Modules\Shared\Contracts;

interface PublicBlogMetaContract
{
    /**
     * @return array<string, mixed>|null
     */
    public function resolvePostMeta(string $slug, string $baseUrl): ?array;

    /**
     * @return list<array{loc: string, lastmod: string, changefreq: string, priority: string}>
     */
    public function sitemapEntries(string $baseUrl): array;
}
