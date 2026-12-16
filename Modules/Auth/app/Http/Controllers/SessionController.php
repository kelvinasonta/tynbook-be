<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Auth\Actions\ListSessionsAndAttemptsAction;
use Modules\Auth\Actions\RevokeUserSessionsAction;

class SessionController extends Controller
{
    public function __construct(
        private readonly ListSessionsAndAttemptsAction $listSessionsAndAttempts,
        private readonly RevokeUserSessionsAction $revokeSessions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;

        return response()->json([
            'sessions' => $this->listSessionsAndAttempts->listSessions($user, $currentTokenId),
        ]);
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

        $this->revokeSessions->revokeTokenById($user, $numericId);

        return response()->json(['message' => 'Session revoked.']);
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        $revoked = $this->revokeSessions->revokeOtherTokens($user, $currentTokenId, $currentSessionId);

        return response()->json([
            'message' => 'All other sessions have been signed out.',
            'revoked_count' => $revoked,
        ]);
    }

    public function loginAttempts(Request $request): JsonResponse
    {
        $status = strtolower((string) $request->query('status', 'all'));

        return response()->json(
            $this->listSessionsAndAttempts->listLoginAttempts($request->user(), $status)
        );
    }
}
