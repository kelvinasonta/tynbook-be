<?php

namespace Modules\Shared\Http\Middleware;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\ModuleManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleEnabled
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {}

    public function handle(Request $request, Closure $next, string $moduleKey): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        abort_if((bool) $user->is_suspended, 403, 'Your platform account has been suspended.');

        $business = $this->resolveBusiness($request, $user);

        abort_if(! $business, 404, 'No active business workspace found.');
        abort_if($business->status === 'suspended', 403, 'This organization has been suspended by platform administration.');
        abort_if($business->status === 'archived', 403, 'This organization has been archived.');
        abort_if($business->status === 'plan_locked', 402, 'This organization is locked under your current plan. Upgrade to Enterprise to regain access.');
        abort_if(! $this->modules->isEnabled($business, $moduleKey), 403, "Module '{$moduleKey}' is disabled for this organization.");

        $request->attributes->set('required_module', $moduleKey);

        return $next($request);
    }

    private function resolveBusiness(Request $request, User $user): ?Business
    {
        $headerOrgId = $request->header('X-Organization-Id') ?? $request->header('X-Business-Id');
        $business = null;

        if ($headerOrgId !== null && $headerOrgId !== '') {
            $rawOrgId = trim((string) $headerOrgId);

            if (Str::isUuid($rawOrgId) || Str::isUlid($rawOrgId)) {
                $business = Business::where('uuid', $rawOrgId)->first();
            } elseif (ctype_digit($rawOrgId)) {
                $business = Business::find((int) $rawOrgId);
            } else {
                abort(400, 'Invalid organization identifier.');
            }

            abort_if(! $business, 404, 'Organization not found.');
        } else {
            $business = $user->activeBusiness();
        }

        if ($business instanceof Business) {
            abort_if(
                $user->isSuspendedInBusiness($business->id),
                403,
                'Your membership in this organization has been suspended.'
            );
            abort_if(! $user->belongsToBusiness($business->id), 403, 'You do not have access to this organization.');
        }

        return $business;
    }
}
