<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\CancelClosureAction;
use Modules\Workspace\Actions\PurgeOrganizationAction;
use Modules\Workspace\Actions\RequestClosureAction;
use Modules\Workspace\Actions\UpdateRetentionAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\PurgeOrganizationRequest;
use Modules\Workspace\Http\Requests\RequestClosureRequest;
use Modules\Workspace\Http\Requests\UpdateRetentionRequest;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\DataOwnershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataOwnershipController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly DataOwnershipService $ownershipService,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.view', 'settings.manage', 'reports.export']);

        return response()->json($this->ownershipService->getOverview($business));
    }

    public function updateRetention(UpdateRetentionRequest $request, UpdateRetentionAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertOwner($request, $business);

        $fresh = $action->execute(
            $business,
            $request->user(),
            (int) $request->validated('audit_retention_days'),
            $request->ip(),
        );

        return response()->json([
            'audit_retention_days' => $fresh->audit_retention_days,
            'business' => new BusinessResource($fresh),
        ]);
    }

    public function requestClosure(RequestClosureRequest $request, RequestClosureAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertOwner($request, $business);

        $fresh = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organizations' => $this->userOrganizationsPayload($request->user(), $fresh),
            'message' => 'Account closure scheduled for 30 days from today. You may export data or cancel closure at any time before then.',
        ]);
    }

    public function cancelClosure(Request $request, CancelClosureAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertOwner($request, $business);

        $fresh = $action->execute($business, $request->user(), $request->ip());

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organizations' => $this->userOrganizationsPayload($request->user(), $fresh),
            'message' => 'Scheduled account closure has been cancelled and workspace restored to active.',
        ]);
    }

    public function purgeOrganization(PurgeOrganizationRequest $request, PurgeOrganizationAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertOwner($request, $business);

        $user = $request->user();
        $result = $action->execute(
            $business,
            $user,
            $request->validated('confirm_business_name'),
            $request->ip(),
        );

        $freshUser = $user->fresh();
        $nextActive = $freshUser?->activeBusiness();

        return response()->json([
            'deleted_business_id' => $result['deleted_business_id'],
            'business' => $nextActive,
            'organizations' => $freshUser ? $this->userOrganizationsPayload($freshUser, $nextActive) : [],
            'message' => "Organization '{$result['deleted_name']}' and all isolated data have been permanently deleted.",
        ]);
    }

    private function assertOwner(Request $request, Business $business): void
    {
        $role = $this->roleInBusiness($request, $business);
        $user = $request->user();

        abort_unless(
            strtolower($role) === 'owner' || (int) $business->owner_id === (int) $user->id,
            403,
            'Only the organization owner can manage retention, closure, or deletion.'
        );
    }
}
