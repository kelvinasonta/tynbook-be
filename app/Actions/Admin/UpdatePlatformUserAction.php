<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpdatePlatformUserData;
use InvalidArgumentException;
use Modules\Auth\Events\AccountStatusChangedEvent;
use Modules\Auth\Models\User;

class UpdatePlatformUserAction
{
    public function execute(User $admin, User $target, UpdatePlatformUserData $data): User
    {
        if ($admin->id === $target->id) {
            if ($data->hasIsSuperAdmin && ! $data->isSuperAdmin) {
                throw new InvalidArgumentException('You cannot remove your own Super Admin privileges.');
            }
            if ($data->hasIsSuspended && $data->isSuspended) {
                throw new InvalidArgumentException('You cannot suspend your own account.');
            }
        }

        $updates = [];
        if ($data->hasName && $data->name !== null) {
            $updates['name'] = $data->name;
        }
        if ($data->hasIsSuspended && $data->isSuspended !== null) {
            $updates['is_suspended'] = $data->isSuspended;
        }
        if ($data->hasIsSuperAdmin && $data->isSuperAdmin !== null) {
            $updates['is_super_admin'] = $data->isSuperAdmin;
        }

        $wasSuspended = (bool) $target->is_suspended;

        if ($updates !== []) {
            $target->forceFill($updates)->save();
        }

        if (
            array_key_exists('is_suspended', $updates)
            && $updates['is_suspended'] !== $wasSuspended
        ) {
            AccountStatusChangedEvent::dispatch($target->fresh(), (bool) $updates['is_suspended']);
        }

        return $target->fresh()->loadCount(['businesses', 'ownedBusinesses']);
    }
}
