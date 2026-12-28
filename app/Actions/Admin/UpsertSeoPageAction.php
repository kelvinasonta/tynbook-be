<?php

namespace App\Actions\Admin;

use App\Data\Admin\SeoPageData;
use App\Models\SeoPage;
use App\Services\Seo\SeoMetaService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class UpsertSeoPageAction
{
    public function __construct(
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, SeoPageData $data, ?SeoPage $existing = null): SeoPage
    {
        $attributes = [
            'route_key' => $data->routeKey,
            'page_label' => $data->pageLabel,
            'meta_title' => $data->metaTitle,
            'meta_description' => $data->metaDescription,
            'meta_keywords' => $data->metaKeywords,
            'canonical_path' => $data->canonicalPath,
            'og_title' => $data->ogTitle,
            'og_description' => $data->ogDescription,
            'og_image_url' => $data->ogImageUrl,
            'og_type' => $data->ogType,
            'twitter_card' => $data->twitterCard,
            'robots' => $data->robots,
            'structured_data_json' => $data->structuredDataJson,
            'include_in_sitemap' => $data->includeInSitemap,
            'sitemap_priority' => $data->sitemapPriority,
            'sitemap_changefreq' => $data->sitemapChangefreq,
            'is_active' => $data->isActive,
            'updated_by' => $admin->id,
        ];

        if ($existing !== null) {
            $existing->update($attributes);
            $page = $existing->fresh('updater:id,name,email');
        } else {
            $page = SeoPage::updateOrCreate(
                ['route_key' => $data->routeKey],
                $attributes,
            )->fresh('updater:id,name,email');
        }

        $this->seoMeta->forgetCache();

        $this->audit->log(null, $admin, 'admin.seo_page_upserted', $page, [
            'route_key' => $page->route_key,
            'meta_title' => $page->meta_title,
            'robots' => $page->robots,
        ], $data->ipAddress);

        return $page;
    }
}
