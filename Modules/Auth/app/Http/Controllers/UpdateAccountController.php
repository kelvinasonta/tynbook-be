<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Auth\Actions\UpdateAccountAction;
use Modules\Auth\Data\UpdateAccountData;
use Modules\Auth\Http\Requests\UpdateAccountRequest;
use Modules\Auth\Http\Resources\UserResource;

class UpdateAccountController extends Controller
{
    public function __invoke(UpdateAccountRequest $request, UpdateAccountAction $updateAccount): JsonResponse
    {
        $updated = $updateAccount->execute(
            $request->user(),
            UpdateAccountData::fromRequest($request)->toArray(),
        );

        return response()->json(['user' => new UserResource($updated)]);
    }
}
