<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Auth\Models\LoginAttempt;
use Modules\Auth\Models\User;

class ListSessionsAndAttemptsAction
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function listSessions(User $user, ?int $currentTokenId): Collection
    {
        return $user->tokens()
            ->where('name', 'not like', 'verify-email-token%')
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(function (PersonalAccessToken $token) use ($currentTokenId): array {
                [$label, $tokenIp] = $this->parseTokenName((string) ($token->name ?? ''));

                return [
                    'id' => 'token:' . $token->id,
                    'name' => $label,
                    'ip_address' => $tokenIp,
                    'last_used_at' => $token->last_used_at?->toIso8601String(),
                    'created_at' => $token->created_at?->toIso8601String(),
                    'is_current' => $currentTokenId !== null && $token->id === $currentTokenId,
                ];
            })
            ->values();
    }

    /**
     * @return array{attempts: Collection<int, array<string, mixed>>|array<int, never>, summary: array{failed_last_24h: int, failed_last_30d: int, total_failed: int}}
     */
    public function listLoginAttempts(User $user, string $status = 'all'): array
    {
        if (! Schema::hasTable('login_attempts')) {
            return [
                'attempts' => [],
                'summary' => [
                    'failed_last_24h' => 0,
                    'failed_last_30d' => 0,
                    'total_failed' => 0,
                ],
            ];
        }

        $baseQuery = LoginAttempt::query()->where(function ($q) use ($user): void {
            $q->where('user_id', $user->id)
                ->orWhere('email', strtolower($user->email));
        });

        $failedLast24h = (clone $baseQuery)
            ->where('successful', false)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $failedLast30d = (clone $baseQuery)
            ->where('successful', false)
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        $totalFailed = (clone $baseQuery)
            ->where('successful', false)
            ->count();

        $listQuery = (clone $baseQuery)->orderByDesc('created_at')->orderByDesc('id');
        if ($status === 'failed') {
            $listQuery->where('successful', false);
        } elseif ($status === 'successful') {
            $listQuery->where('successful', true);
        }

        $attempts = $listQuery->limit(30)->get()->map(fn (LoginAttempt $attempt) => [
            'id' => $attempt->id,
            'successful' => (bool) $attempt->successful,
            'failure_reason' => $attempt->failure_reason,
            'device' => $attempt->device_label ?: LoginAttemptAction::formatDeviceLabel((string) ($attempt->user_agent ?? '')),
            'ip_address' => $attempt->ip_address,
            'attempted_at' => $attempt->created_at?->toIso8601String(),
        ])->values();

        return [
            'attempts' => $attempts,
            'summary' => [
                'failed_last_24h' => $failedLast24h,
                'failed_last_30d' => $failedLast30d,
                'total_failed' => $totalFailed,
            ],
        ];
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function parseTokenName(string $rawName): array
    {
        $trimmed = trim($rawName);
        if ($trimmed === '') {
            return ['Web Browser Session', null];
        }

        if (! str_contains($trimmed, ' | ')) {
            return [$trimmed, null];
        }

        $parts = explode(' | ', $trimmed, 3);
        $ip = isset($parts[1]) && filter_var(trim($parts[1]), FILTER_VALIDATE_IP) ? trim($parts[1]) : null;
        $ua = $parts[2] ?? '';

        return [
            $ua !== '' ? LoginAttemptAction::formatDeviceLabel($ua) : 'Web Browser Session',
            $ip,
        ];
    }
}
