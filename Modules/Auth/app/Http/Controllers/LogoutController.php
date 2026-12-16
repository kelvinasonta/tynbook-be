<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Auth\Actions\RevokeUserSessionsAction;
use Modules\Shared\Services\AuditLogger;

class LogoutController extends Controller
{
    public function __invoke(
        Request $request,
        AuditLogger $audit,
        RevokeUserSessionsAction $revokeSessions,
    ): JsonResponse {
        $user = $request->user();
        $active = $user?->activeBusiness();
        if ($active && $user) {
            $audit->log($active, $user, 'auth.logout', $user, [], $request->ip());
        }

        $currentToken = $user?->currentAccessToken();
        if ($user && $currentToken instanceof PersonalAccessToken) {
            $revokeSessions->revokeTokenById($user, $currentToken->id);
        }

        return response()->json(['message' => 'Logged out']);
    }
}
