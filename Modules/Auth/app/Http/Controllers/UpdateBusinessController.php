<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Auth\Actions\UpdateBusinessAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Auth\Http\Requests\UpdateBusinessRequest;
use Modules\Workspace\Http\Resources\BusinessResource;
use Illuminate\Http\JsonResponse;

class UpdateBusinessController extends Controller
{
    use ResolvesBusiness;

    public function __invoke(UpdateBusinessRequest $request, UpdateBusinessAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.edit', 'settings.manage']);

        $fresh = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json([
            'business' => new BusinessResource($fresh),
            'organizations' => $this->userOrganizationsPayload($request->user(), $fresh),
        ]);
    }
}
