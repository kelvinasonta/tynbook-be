<?php

namespace App\Actions\Admin;

use App\Models\SeoPage;
use App\Services\Seo\SeoMetaService;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class DeleteSeoPageAction
{
    public function __construct(
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $admin, SeoPage $page, ?string $ipAddress = null): void
    {
        $routeKey = $page->route_key;
        $page->delete();
        $this->seoMeta->forgetCache();

        $this->audit->log(null, $admin, 'admin.seo_page_deleted', null, [
            'route_key' => $routeKey,
        ], $ipAddress);
    }
}
