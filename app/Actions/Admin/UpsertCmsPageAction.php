<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpsertCmsPageData;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\CmsPage;

class UpsertCmsPageAction
{
    public function execute(User $admin, UpsertCmsPageData $data): CmsPage
    {
        return CmsPage::updateOrCreate(
            ['slug' => $data->slug],
            [
                'title' => $data->title,
                'subtitle' => $data->subtitle,
                'content' => $data->content,
                'metadata' => $data->metadata,
                'is_published' => $data->isPublished,
                'updated_by' => $admin->id,
            ],
        );
    }

    public function delete(CmsPage $page): void
    {
        $page->delete();
    }
}
