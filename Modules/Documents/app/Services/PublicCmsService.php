<?php

namespace Modules\Documents\Services;

use Modules\Documents\Actions\QueryPublicCmsAction;
use Modules\Workspace\Models\CmsPage;

class PublicCmsService
{
    public function __construct(
        private readonly QueryPublicCmsAction $cmsQueries,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function pagesAndAnnouncements(string $audience = ''): array
    {
        return $this->cmsQueries->pagesAndAnnouncements($audience);
    }

    public function findPublishedPage(string $slug): CmsPage
    {
        return $this->cmsQueries->findPublishedPage($slug);
    }

    public function ensureDefaultPages(): void
    {
        $this->cmsQueries->ensureDefaultPages();
    }
}
