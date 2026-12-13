<?php

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Auth\Exceptions\EmailNotVerified;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->hasVerifiedEmail()) {
            Log::warning('Unverified user attempted access to protected route.', [
                'user_id' => $user->id,
                'email' => $user->email,
                'path' => $request->path(),
                'method' => $request->method(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            throw new EmailNotVerified();
        }

        $token = $user?->currentAccessToken();
        if ($token instanceof PersonalAccessToken
            && in_array('verify-email', $token->abilities ?? [], true)
            && ! in_array('*', $token->abilities ?? [], true)) {
            throw new EmailNotVerified('Temporary verification token cannot access this resource.');
        }

        return $next($request);
    }
}
