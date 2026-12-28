<?php

namespace App\Actions\Admin;

use App\Models\SeoPage;
use App\Services\Seo\SeoMetaService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class SeedDefaultSeoPagesAction
{
    public function __construct(
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{seeded_count: int, total_count: int}
     */
    public function execute(User $admin, bool $overwrite = false, ?string $ipAddress = null): array
    {
        $seeded = 0;
        foreach ($this->seoMeta->defaultDefinitions() as $def) {
            $routeKey = SeoPage::normalizeRouteKey((string) $def['route_key']);
            $payload = [
                'page_label' => (string) $def['page_label'],
                'meta_title' => (string) $def['meta_title'],
                'meta_description' => (string) $def['meta_description'],
                'meta_keywords' => $def['meta_keywords'] ?? [],
                'og_type' => (string) ($def['og_type'] ?? 'website'),
                'twitter_card' => (string) ($def['twitter_card'] ?? 'summary_large_image'),
                'robots' => (string) ($def['robots'] ?? 'index, follow'),
                'structured_data_json' => $def['structured_data_json'] ?? null,
                'include_in_sitemap' => (bool) ($def['include_in_sitemap'] ?? true),
                'sitemap_priority' => (float) ($def['sitemap_priority'] ?? 0.7),
                'sitemap_changefreq' => (string) ($def['sitemap_changefreq'] ?? 'weekly'),
                'is_active' => true,
                'updated_by' => $admin->id,
            ];

            if ($overwrite) {
                SeoPage::updateOrCreate(['route_key' => $routeKey], $payload);
                $seeded++;
            } else {
                $record = SeoPage::firstOrCreate(['route_key' => $routeKey], $payload);
                if ($record->wasRecentlyCreated) {
                    $seeded++;
                }
            }
        }

        $this->seoMeta->forgetCache();

        $this->audit->log(null, $admin, 'admin.seo_pages_seeded', null, [
            'seeded_count' => $seeded,
            'overwrite' => $overwrite,
        ], $ipAddress);

        return [
            'seeded_count' => $seeded,
            'total_count' => SeoPage::query()->count(),
        ];
    }
}
