<?php

namespace App\Actions\Admin;

use App\Data\Admin\ToggleMaintenanceData;
use Modules\Auth\Models\User;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;

class ToggleMaintenanceModeAction
{
    public function execute(User $admin, ToggleMaintenanceData $data): PlatformSetting
    {
        $existing = PlatformSetting::where('key', 'maintenance_mode')->first();
        $currentEnabled = (bool) ($existing?->value['enabled'] ?? false);
        $nextEnabled = $data->hasEnabled && $data->enabled !== null
            ? $data->enabled
            : ! $currentEnabled;

        $defaultMessage = PlatformBrand::name().' Business OS is undergoing scheduled maintenance. Please try again shortly.';
        $message = $data->message
            ?? ($existing?->value['message'] ?? $defaultMessage);

        return PlatformSetting::updateOrCreate(
            ['key' => 'maintenance_mode'],
            [
                'value' => [
                    'enabled' => $nextEnabled,
                    'message' => $message,
                ],
                'updated_by' => $admin->id,
            ],
        );
    }
}
