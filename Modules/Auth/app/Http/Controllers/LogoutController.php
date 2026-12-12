<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Shared\Services\AuditLogger;

class LogoutController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        $active = $user?->activeBusiness();
        if ($active && $user) {
            $audit->log($active, $user, 'auth.logout', $user, [], $request->ip());
        }

        $currentToken = $user?->currentAccessToken();
        if ($currentToken instanceof PersonalAccessToken) {
            $currentToken->delete();
        }

        return response()->json(['message' => 'Logged out']);
    }
}
