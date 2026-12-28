<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpsertSeoPageRequest;
use App\Models\SeoPage;

readonly class SeoPageData
{
    /**
     * @param  list<string>  $metaKeywords
     * @param  array<string, mixed>|null  $structuredDataJson
     */
    public function __construct(
        public string $routeKey,
        public string $pageLabel,
        public string $metaTitle,
        public string $metaDescription,
        public array $metaKeywords,
        public ?string $canonicalPath,
        public ?string $ogTitle,
        public ?string $ogDescription,
        public ?string $ogImageUrl,
        public string $ogType,
        public string $twitterCard,
        public string $robots,
        public ?array $structuredDataJson,
        public bool $includeInSitemap,
        public float $sitemapPriority,
        public string $sitemapChangefreq,
        public bool $isActive,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(UpsertSeoPageRequest $request): self
    {
        $v = $request->validated();
        $keywords = [];
        if (is_array($v['meta_keywords'] ?? null)) {
            $keywords = array_values(array_unique(array_filter(
                array_map(static fn (mixed $k): string => trim((string) $k), $v['meta_keywords']),
                static fn (string $k): bool => $k !== '',
            )));
        }

        return new self(
            routeKey: SeoPage::normalizeRouteKey((string) $v['route_key']),
            pageLabel: trim((string) $v['page_label']),
            metaTitle: trim((string) $v['meta_title']),
            metaDescription: trim((string) $v['meta_description']),
            metaKeywords: $keywords,
            canonicalPath: isset($v['canonical_path']) && trim((string) $v['canonical_path']) !== '' ? trim((string) $v['canonical_path']) : null,
            ogTitle: isset($v['og_title']) && trim((string) $v['og_title']) !== '' ? trim((string) $v['og_title']) : null,
            ogDescription: isset($v['og_description']) && trim((string) $v['og_description']) !== '' ? trim((string) $v['og_description']) : null,
            ogImageUrl: isset($v['og_image_url']) && trim((string) $v['og_image_url']) !== '' ? trim((string) $v['og_image_url']) : null,
            ogType: (string) ($v['og_type'] ?? 'website'),
            twitterCard: (string) ($v['twitter_card'] ?? 'summary_large_image'),
            robots: (string) ($v['robots'] ?? 'index, follow'),
            structuredDataJson: is_array($v['structured_data_json'] ?? null) ? $v['structured_data_json'] : null,
            includeInSitemap: (bool) ($v['include_in_sitemap'] ?? true),
            sitemapPriority: round((float) ($v['sitemap_priority'] ?? 0.7), 1),
            sitemapChangefreq: (string) ($v['sitemap_changefreq'] ?? 'weekly'),
            isActive: (bool) ($v['is_active'] ?? true),
            ipAddress: $request->ip(),
        );
    }
}
