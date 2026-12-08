<?php

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;
use Modules\Workspace\Models\Business;

Broadcast::channel('user.{userId}', function ($user, string|int $userId): bool {
    if ($user->is_suspended) {
        return false;
    }

    $raw = trim((string) $userId);
    if (Str::isUlid($raw) || Str::isUuid($raw)) {
        return $user->uuid === $raw;
    }

    return ctype_digit($raw) && (int) $user->id === (int) $raw;
});

Broadcast::channel('business.{businessId}', function ($user, string|int $businessId): array|bool {
    if ($user->is_suspended) {
        return false;
    }

    $raw = trim((string) $businessId);
    if (Str::isUlid($raw) || Str::isUuid($raw)) {
        $business = Business::where('uuid', $raw)->first();
    } elseif (ctype_digit($raw)) {
        $business = Business::find((int) $raw);
    } else {
        return false;
    }

    if (! $business || $business->status !== 'active') {
        return false;
    }

    if (! $user->belongsToBusiness($business->id)) {
        return false;
    }

    return [
        'id' => $user->uuid,
        'ulid' => $user->uuid,
        'name' => $user->name,
        'role' => $user->roleInBusiness($business) ?? 'staff',
    ];
});

Broadcast::channel('admin.platform', function ($user): bool {
    return (bool) ($user->is_super_admin && ! $user->is_suspended);
});
