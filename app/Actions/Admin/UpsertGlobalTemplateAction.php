<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpsertGlobalTemplateData;
use Modules\Auth\Models\User;
use Modules\Notifications\Models\GlobalNotificationTemplate;

class UpsertGlobalTemplateAction
{
    public function execute(User $admin, UpsertGlobalTemplateData $data): GlobalNotificationTemplate
    {
        return GlobalNotificationTemplate::updateOrCreate(
            ['slug' => $data->slug],
            [
                'name' => $data->name,
                'channel' => $data->channel,
                'event_key' => $data->eventKey,
                'subject' => $data->subject,
                'body' => $data->body,
                'is_active' => $data->isActive,
                'updated_by' => $admin->id,
            ],
        );
    }
}
