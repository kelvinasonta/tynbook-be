<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Auth\Models\LoginAttempt;

class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;

        $sessions = $user->tokens()
            ->where('name', 'not like', 'verify-email-token%')
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(function (PersonalAccessToken $token) use ($currentTokenId): array {
                [$label, $tokenIp] = $this->parseTokenName((string) ($token->name ?? ''));

                return [
                    'id' => 'token:'.$token->id,
                    'name' => $label,
                    'ip_address' => $tokenIp,
                    'last_used_at' => $token->last_used_at?->toIso8601String(),
                    'created_at' => $token->created_at?->toIso8601String(),
                    'is_current' => $currentTokenId !== null && $token->id === $currentTokenId,
                ];
            })
            ->values();

        return response()->json(['sessions' => $sessions]);
    }

    public function destroy(Request $request, string $tokenId): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;

        $numericId = str_starts_with($tokenId, 'token:') ? (int) substr($tokenId, 6) : (int) $tokenId;
        if ($currentTokenId !== null && $numericId === $currentTokenId) {
            return response()->json(['message' => 'Use sign out to end your current session.'], 422);
        }

        $user->tokens()->where('id', $numericId)->delete();

        return response()->json(['message' => 'Session revoked.']);
    }

    public function loginAttempts(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = strtolower((string) $request->query('status', 'all'));

        if (! Schema::hasTable('login_attempts')) {
            return response()->json([
                'attempts' => [],
                'summary' => [
                    'failed_last_24h' => 0,
                    'failed_last_30d' => 0,
                    'total_failed' => 0,
                ],
            ]);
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
            'device' => $attempt->device_label ?: $this->formatUserAgentLabel((string) ($attempt->user_agent ?? '')),
            'ip_address' => $attempt->ip_address,
            'attempted_at' => $attempt->created_at?->toIso8601String(),
        ])->values();

        return response()->json([
            'attempts' => $attempts,
            'summary' => [
                'failed_last_24h' => $failedLast24h,
                'failed_last_30d' => $failedLast30d,
                'total_failed' => $totalFailed,
            ],
        ]);
    }

    private function formatUserAgentLabel(string $ua): string
    {
        if ($ua === '') {
            return 'Web Browser Session';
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

    /**
     * Parse token names formatted as "spa-token | <ip> | <user-agent>" into [label, ip].
     *
     * @return array{0: string, 1: ?string}
     */
    private function parseTokenName(string $rawName): array
    {
        $trimmed = trim($rawName);
        if ($trimmed === '') {
            return ['Web Browser Session', null];
        }

        if (str_contains($trimmed, '|')) {
            $parts = array_map('trim', explode('|', $trimmed, 3));
            $ip = isset($parts[1]) && filter_var($parts[1], FILTER_VALIDATE_IP) ? $parts[1] : null;
            $ua = $parts[2] ?? '';
            if ($ua !== '') {
                return [$this->formatUserAgentLabel($ua), $ip];
            }

            return ['Web Browser Session', $ip];
        }

        if (str_starts_with($trimmed, 'Mozilla/')) {
            return [$this->formatUserAgentLabel($trimmed), null];
        }

        if ($trimmed === 'spa-token') {
            return ['Web Browser Session', null];
        }

        return [$trimmed, null];
    }
}
