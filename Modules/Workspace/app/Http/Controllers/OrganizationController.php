<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\CreateOrganizationAction;
use Modules\Shared\Actions\DeleteOrganizationLogoAction;
use Modules\Workspace\Actions\SwitchOrganizationAction;
use Modules\Workspace\Actions\UpdateOrganizationAction;
use Modules\Workspace\Data\InvoicePreferencesData;
use Modules\Workspace\Http\Requests\UpdateInvoicePreferencesRequest;
use Modules\Workspace\Services\OrganizationService;
use Modules\Shared\Actions\UploadOrganizationLogoAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\StoreOrganizationRequest;
use Modules\Workspace\Http\Requests\UpdateOrganizationRequest;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Shared\Http\Requests\UploadOrganizationLogoRequest;
use Modules\Workspace\Models\Business;
use Modules\Shared\Services\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationController extends Controller
{
    use ResolvesBusiness;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $active = $user->activeBusiness();

        return response()->json([
            'organizations' => $this->userOrganizationsPayload($user, $active),
            'active_business_id' => $active?->uuid,
        ]);
    }

    public function store(
        StoreOrganizationRequest $request,
        CreateOrganizationAction $action,
        \Modules\Subscription\Services\EntitlementService $entitlements,
    ): JsonResponse {
        $user = $request->user();
        $ownedCount = $user->ownedBusinesses()->count();
        $ownedSource = $user->ownedBusinesses()->first();
        if ($ownedCount >= 1 && $ownedSource) {
            if (! $entitlements->canUseFeature($ownedSource, 'multi_org')) {
                return response()->json([
                    'code' => 'plan_upgrade_required',
                    'required_plan' => 'enterprise',
                    'message' => 'Multi-organization workspaces are available on the Enterprise plan.',
                ], 402);
            }

            $limit = $entitlements->workspacesLimitFor($ownedSource);
            if ($limit !== null && $ownedCount >= $limit) {
                return response()->json([
                    'code' => 'workspace_limit_reached',
                    'limit' => $limit,
                    'current' => $ownedCount,
                    'message' => "Your Enterprise plan includes up to {$limit} workspaces. Contact our onboarding team to add more entities.",
                ], 402);
            }
        }

        $fresh = $action->execute($user, $request->validated(), $request->ip());

        return response()->json([
            'organization' => $this->formatOrganizationSummary($fresh, $user, $fresh->id),
            'business' => new BusinessResource($fresh),
            'role' => 'owner',
            'permissions' => PermissionCatalog::allKeys(),
            'organizations' => $this->userOrganizationsPayload($user->fresh(), $fresh),
        ], 201);
    }

    public function show(Request $request, Business $organization): JsonResponse
    {
        $user = $request->user();
        $role = $this->roleInBusiness($request, $organization);
        $this->assertOrganizationActive($organization);
        $active = $user->activeBusiness();

        $organization->loadCount(['users', 'invoices']);

        return response()->json([
            'organization' => $this->formatOrganizationSummary($organization, $user, $active?->id),
            'role' => $role,
        ]);
    }

    public function update(
        UpdateOrganizationRequest $request,
        Business $organization,
        UpdateOrganizationAction $action,
    ): JsonResponse {
        $this->authorizeAnyPermission($request, $organization, ['settings.edit', 'settings.manage']);
        $this->assertOrganizationActive($organization);

        $user = $request->user();
        $fresh = $action->execute($organization, $user, $request->validated(), $request->ip());
        $active = $user->activeBusiness();

        return response()->json([
            'organization' => $this->formatOrganizationSummary($fresh, $user, $active?->id),
            'business' => new BusinessResource($fresh),
            'organizations' => $this->userOrganizationsPayload($user, $active),
        ]);
    }

    public function updateInvoicePreferences(
        UpdateInvoicePreferencesRequest $request,
        Business $organization,
        OrganizationService $organizationService,
    ): JsonResponse {
        $this->authorizeAnyPermission($request, $organization, ['settings.edit', 'settings.manage', 'invoices.create']);
        $this->assertOrganizationActive($organization);

        $dto = InvoicePreferencesData::fromRequest($request->validated());
        $fresh = $organizationService->updateInvoicePreferences($organization, $dto);
        $user = $request->user();
        $active = $user->activeBusiness();

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organization' => $this->formatOrganizationSummary($fresh, $user, $active?->id),
            'invoice_preferences' => $fresh->invoice_preferences,
        ]);
    }

    public function switchActive(
        Request $request,
        Business $organization,
        SwitchOrganizationAction $action,
    ): JsonResponse {
        if ($organization->status === 'plan_locked') {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'enterprise',
                'message' => 'This workspace is locked because your account is not on the Enterprise plan.',
            ], 402);
        }

        $user = $request->user();
        $role = $this->roleInBusiness($request, $organization);
        $this->assertOrganizationActive($organization);
        $result = $action->execute($organization, $user, $request->ip());
        $fresh = $result['business'];

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organization' => $this->formatOrganizationSummary($fresh, $user, $fresh->id),
            'role' => $role,
            'permissions' => $result['permissions'],
            'organizations' => $this->userOrganizationsPayload($user->fresh(), $fresh),
        ]);
    }

    public function uploadLogo(
        UploadOrganizationLogoRequest $request,
        Business $organization,
        UploadOrganizationLogoAction $action,
    ): JsonResponse {
        $this->authorizePermission($request, $organization, 'settings.manage');
        $this->assertOrganizationActive($organization);

        $user = $request->user();
        try {
            $fresh = $action->execute($organization, $user, $request->file('logo'), $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $active = $user->activeBusiness();

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organization' => $this->formatOrganizationSummary($fresh, $user, $active?->id),
            'organizations' => $this->userOrganizationsPayload($user, $active),
            'logo_url' => $fresh->logo_url,
        ]);
    }

    public function deleteLogo(
        Request $request,
        Business $organization,
        DeleteOrganizationLogoAction $action,
    ): JsonResponse {
        $this->authorizePermission($request, $organization, 'settings.manage');
        $this->assertOrganizationActive($organization);

        $user = $request->user();
        $fresh = $action->execute($organization, $user, $request->ip());
        $active = $user->activeBusiness();

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organization' => $this->formatOrganizationSummary($fresh, $user, $active?->id),
            'organizations' => $this->userOrganizationsPayload($user, $active),
        ]);
    }

    public function publicLogo(Business $organization): StreamedResponse
    {
        $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));
        abort_if(empty($organization->logo_path) || ! $disk->exists($organization->logo_path), 404);

        return $disk->response($organization->logo_path, null, [
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertOrganizationActive(Business $organization): void
    {
        abort_if($organization->status === 'suspended', 403, 'This organization has been suspended by platform administration.');
        abort_if($organization->status === 'archived', 403, 'This organization has been archived.');
        abort_if($organization->status === 'plan_locked', 402, 'This organization is locked under your current plan. Upgrade to Enterprise to regain access.');
    }
}
