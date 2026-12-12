<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\LoginAttempt;
use Modules\Auth\Models\User;
use Modules\Shared\Data\RequestContextData;

class LoginAttemptAction
{
    public function execute(
        string $email,
        bool $successful,
        RequestContextData $context = new RequestContextData(),
        ?string $failureReason = null,
        ?int $userId = null,
    ): void {
        if (! Schema::hasTable('login_attempts')) {
            return;
        }

        $normalizedEmail = strtolower(trim($email));
        $resolvedUserId = $userId ?? User::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->value('id');

        $ua = (string) ($context->userAgent ?? '');

        LoginAttempt::create([
            'user_id' => $resolvedUserId,
            'email' => Str::limit($normalizedEmail, 255, ''),
            'successful' => $successful,
            'failure_reason' => $successful ? null : ($failureReason ?: 'invalid_credentials'),
            'ip_address' => $context->ipAddress ? Str::limit($context->ipAddress, 45, '') : null,
            'user_agent' => $ua !== '' ? Str::limit($ua, 512, '') : null,
            'device_label' => self::formatDeviceLabel($ua),
            'created_at' => now(),
        ]);
    }

    public static function formatDeviceLabel(string $ua): string
    {
        if ($ua === '') {
            return 'Web Browser';
        }
        $browser = str_contains($ua, 'Edg') ? 'Edge'
            : (str_contains($ua, 'Chrome') ? 'Chrome'
            : (str_contains($ua, 'Firefox') ? 'Firefox'
            : (str_contains($ua, 'Safari') ? 'Safari' : 'Browser')));
        $os = str_contains($ua, 'Mac') ? 'macOS'
            : (str_contains($ua, 'Windows') ? 'Windows'
            : (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') ? 'iOS'
            : (str_contains($ua, 'Android') ? 'Android'
            : (str_contains($ua, 'Linux') ? 'Linux' : 'Device'))));

        return "{$browser} on {$os}";
    }
}
