<?php

namespace App\Services\Seo;

use App\Models\SeoPage;
use Modules\Shared\Contracts\PublicBlogMetaContract;

class SitemapService
{
    public function __construct(
        private readonly SeoMetaService $seoMeta,
    ) {}

    public function generateXml(): string
    {
        $baseUrl = $this->seoMeta->baseUrl();
        $entries = [];

        $dbPages = SeoPage::query()
            ->where('is_active', true)
            ->orderBy('route_key')
            ->get()
            ->keyBy('route_key');

        // Start with active DB rows
        foreach ($dbPages as $page) {
            if (! $page->include_in_sitemap) {
                continue;
            }
            if (str_contains($page->route_key, ':')) {
                continue;
            }
            if (str_contains(strtolower((string) $page->robots), 'noindex')) {
                continue;
            }
            if ($this->seoMeta->isPrivateNoIndexPath($page->route_key)) {
                continue;
            }

            $loc = $page->route_key === '/' ? $baseUrl : $baseUrl.$page->route_key;
            $entries[$page->route_key] = [
                'loc' => $loc,
                'lastmod' => $page->updated_at?->toAtomString() ?? now()->toAtomString(),
                'changefreq' => $page->sitemap_changefreq ?: 'weekly',
                'priority' => number_format((float) $page->sitemap_priority, 1, '.', ''),
            ];
        }

        // Fill in defaults for public routes not yet overridden in DB
        foreach ($this->seoMeta->defaultDefinitions() as $def) {
            $key = (string) $def['route_key'];
            if (isset($dbPages[$key]) || isset($entries[$key])) {
                continue;
            }
            if (empty($def['include_in_sitemap']) || str_contains($key, ':')) {
                continue;
            }

            $loc = $key === '/' ? $baseUrl : $baseUrl.$key;
            $entries[$key] = [
                'loc' => $loc,
                'lastmod' => now()->startOfDay()->toAtomString(),
                'changefreq' => (string) ($def['sitemap_changefreq'] ?? 'weekly'),
                'priority' => number_format((float) ($def['sitemap_priority'] ?? 0.7), 1, '.', ''),
            ];
        }

        // Append dynamic published blog posts when the Blog module is enabled
        if (app()->bound(PublicBlogMetaContract::class)) {
            foreach (app(PublicBlogMetaContract::class)->sitemapEntries($baseUrl) as $blogEntry) {
                $entries[] = $blogEntry;
            }
        }

        $xml = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($entries as $entry) {
            $loc = htmlspecialchars($entry['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lastmod = htmlspecialchars($entry['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $changefreq = htmlspecialchars($entry['changefreq'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $priority = htmlspecialchars($entry['priority'], ENT_XML1 | ENT_QUOTES, 'UTF-8');

            $xml[] = '  <url>';
            $xml[] = "    <loc>{$loc}</loc>";
            $xml[] = "    <lastmod>{$lastmod}</lastmod>";
            $xml[] = "    <changefreq>{$changefreq}</changefreq>";
            $xml[] = "    <priority>{$priority}</priority>";
            $xml[] = '  </url>';
        }

        $xml[] = '</urlset>';

        return implode("\n", $xml)."\n";
    }

    public function generateRobotsTxt(): string
    {
        $baseUrl = $this->seoMeta->baseUrl();

        return implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /api/',
            'Disallow: /org/',
            'Disallow: /admin/',
            'Disallow: /auth',
            'Disallow: /login',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            'Disallow: /verify-email',
            'Disallow: /invite/',
            'Disallow: /i/',
            'Disallow: /c/',
            'Disallow: /r/',
            '',
            "Sitemap: {$baseUrl}/sitemap.xml",
            '',
        ]);
    }
}
