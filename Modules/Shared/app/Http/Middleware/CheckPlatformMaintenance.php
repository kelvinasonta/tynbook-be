<?php

namespace Modules\Shared\Http\Middleware;

use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class CheckPlatformMaintenance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->is('api/admin/*')
            || $request->is('api/auth/login')
            || $request->is('api/auth/logout')
            || $request->is('api/auth/me')
            || $request->is('api/public/cms*')
            || $request->is('api/public/blog*')
            || $request->is('api/public/team*')
            || $request->is('api/webhooks/*')
        ) {
            return $next($request);
        }

        try {
            if (! Schema::hasTable('platform_settings')) {
                return $next($request);
            }

            $setting = PlatformSetting::where('key', 'maintenance_mode')->first();
            $enabled = (bool) ($setting?->value['enabled'] ?? false);

            $user = $request->user() ?? Auth::guard('sanctum')->user();
            $isActiveSuperAdmin = $user !== null && (bool) $user->is_super_admin && ! (bool) $user->is_suspended;

            if ($enabled && ! $isActiveSuperAdmin) {
                $brandName = PlatformBrand::name();

                return response()->json([
                    'message' => (string) ($setting->value['message'] ?? "{$brandName} Business OS is undergoing scheduled maintenance. Please try again shortly."),
                    'maintenance_mode' => true,
                ], 503);
            }
        } catch (\Throwable) {
            return $next($request);
        }

        return $next($request);
    }
}
