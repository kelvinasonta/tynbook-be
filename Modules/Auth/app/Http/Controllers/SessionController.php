<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;

class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        $sessions = collect();

        if (Schema::hasTable('sessions')) {
            $dbSessions = DB::table('sessions')
                ->where('user_id', $user->id)
                ->orderByDesc('last_activity')
                ->limit(25)
                ->get();

            foreach ($dbSessions as $row) {
                $sessions->push([
                    'id' => 'session:'.$row->id,
                    'name' => $this->formatUserAgentLabel((string) ($row->user_agent ?? '')),
                    'ip_address' => $row->ip_address,
                    'last_used_at' => $row->last_activity ? Carbon::createFromTimestamp((int) $row->last_activity)->toIso8601String() : null,
                    'created_at' => null,
                    'is_current' => $currentSessionId !== null && $row->id === $currentSessionId,
                ]);
            }
        }

        $tokens = $user->tokens()->latest('id')->limit(25)->get();
        foreach ($tokens as $token) {
            $sessions->push([
                'id' => 'token:'.$token->id,
                'name' => $token->name ?: 'API / Browser Token',
                'ip_address' => null,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'is_current' => $currentTokenId !== null && $token->id === $currentTokenId,
            ]);
        }

        if (! $sessions->contains('is_current', true)) {
            $sessions->prepend([
                'id' => 'current-web',
                'name' => $this->formatUserAgentLabel((string) ($request->userAgent() ?? '')),
                'ip_address' => $request->ip(),
                'last_used_at' => now()->toIso8601String(),
                'created_at' => now()->toIso8601String(),
                'is_current' => true,
            ]);
        }

        return response()->json(['sessions' => $sessions->values()]);
    }

    public function destroy(Request $request, string $tokenId): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        if ($tokenId === 'current-web') {
            return response()->json(['message' => 'Use sign out to end your current session.'], 422);
        }

        if (str_starts_with($tokenId, 'session:')) {
            $sid = substr($tokenId, 8);
            if ($currentSessionId !== null && $sid === $currentSessionId) {
                return response()->json(['message' => 'Use sign out to end your current session.'], 422);
            }
            DB::table('sessions')->where('user_id', $user->id)->where('id', $sid)->delete();

            return response()->json(['message' => 'Session revoked.']);
        }

        $numericId = str_starts_with($tokenId, 'token:') ? (int) substr($tokenId, 6) : (int) $tokenId;
        if ($currentTokenId !== null && $numericId === $currentTokenId) {
            return response()->json(['message' => 'Use sign out to end your current session.'], 422);
        }

        $user->tokens()->where('id', $numericId)->delete();

        return response()->json(['message' => 'Session revoked.']);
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
}
