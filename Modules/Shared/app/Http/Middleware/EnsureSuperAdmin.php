<?php

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_super_admin || $user->is_suspended) {
            return response()->json([
                'message' => 'Platform Super Admin privileges are required.',
            ], 403);
        }

        return $next($request);
    }
}
