<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\AcceptInvitationAction;
use Modules\Workspace\Actions\InviteMemberAction;
use Modules\Workspace\Actions\RemoveMemberAction;
use Modules\Workspace\Actions\ResendInvitationAction;
use Modules\Workspace\Actions\RevokeInvitationAction;
use Modules\Workspace\Actions\SendInvitationAction;
use Modules\Workspace\Actions\UpdateMemberPermissionsAction;
use Modules\Workspace\Actions\UpdateMemberRoleAction;
use Modules\Workspace\Actions\UpdateMemberStatusAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\AcceptInvitationRequest;
use Modules\Workspace\Http\Requests\InviteMemberRequest;
use Modules\Workspace\Http\Requests\SendInvitationRequest;
use Modules\Workspace\Http\Requests\UpdateMemberPermissionsRequest;
use Modules\Workspace\Http\Requests\UpdateMemberRoleRequest;
use Modules\Workspace\Http\Requests\UpdateMemberStatusRequest;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Auth\Models\User;
use Modules\Auth\Services\AuthService;
use Modules\Shared\Data\RequestContextData;
use Modules\Workspace\Http\Resources\BusinessResource;
use Modules\Workspace\Services\TeamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeamController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly TeamService $teamService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'team.view');

        return response()->json($this->teamService->listTeamData($business));
    }

    public function sendInvitation(SendInvitationRequest $request, SendInvitationAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'team.create');

        return response()->json(
            $action->execute($business, $request->user(), $request->validated(), $request->ip()),
            201
        );
    }

    public function resendInvitation(
        Request $request,
        TeamInvitation $invitation,
        ResendInvitationAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invitation->business_id, $business);
        $this->authorizePermission($request, $business, 'team.create');

        return response()->json(
            $action->execute($business, $invitation, $request->user(), $request->input('frontend_url'), $request->ip())
        );
    }

    public function revokeInvitation(
        Request $request,
        TeamInvitation $invitation,
        RevokeInvitationAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($invitation->business_id, $business);
        $this->authorizePermission($request, $business, 'team.delete');

        return response()->json([
            'invitation' => $action->execute($business, $invitation, $request->user(), $request->ip()),
        ]);
    }

    public function showPublicInvitation(string $token): JsonResponse
    {
        return response()->json($this->teamService->getPublicInvitation($token));
    }

    public function acceptInvitation(
        AcceptInvitationRequest $request,
        string $token,
        AcceptInvitationAction $action,
        AuthService $authService,
    ): JsonResponse {
        $result = $action->execute($token, $request->user('sanctum'), $request->validated(), $request->ip(), issueToken: false);
        $issuedToken = $authService->issueToken(
            $result['user'],
            RequestContextData::fromRequest($request),
        );

        return response()->json([
            'token' => $issuedToken,
            'user' => new UserResource($result['user']),
            'business' => new BusinessResource($result['business']),
            'role' => $result['role'],
            'permissions' => $result['permissions'],
            'organizations' => $this->userOrganizationsPayload($result['user'], $result['business']),
        ]);
    }

    public function invite(InviteMemberRequest $request, InviteMemberAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'team.create');

        return response()->json([
            'member' => $action->execute($business, $request->user(), $request->validated(), $request->ip()),
        ], 201);
    }

    public function updateRole(
        UpdateMemberRoleRequest $request,
        User $user,
        UpdateMemberRoleAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['team.edit', 'team.manage']);

        $effective = $action->execute(
            $business,
            $request->user(),
            $user,
            $request->validated('role'),
            $request->ip(),
        );

        return response()->json([
            'message' => 'Role updated.',
            'effective_permissions' => $effective,
        ]);
    }

    public function updateStatus(
        UpdateMemberStatusRequest $request,
        User $user,
        UpdateMemberStatusAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['team.edit', 'team.manage']);

        $status = $action->execute(
            $business,
            $request->user(),
            $user,
            $request->validated('status'),
            $request->ip(),
        );

        return response()->json(['status' => $status]);
    }

    public function updatePermissions(
        UpdateMemberPermissionsRequest $request,
        User $user,
        UpdateMemberPermissionsAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'team.manage');

        return response()->json(
            $action->execute($business, $request->user(), $user, $request->validated(), $request->ip())
        );
    }

    public function remove(Request $request, User $user, RemoveMemberAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'team.delete');

        $action->execute($business, $request->user(), $user, $request->ip());

        return response()->json(['message' => 'Member removed.']);
    }
}
