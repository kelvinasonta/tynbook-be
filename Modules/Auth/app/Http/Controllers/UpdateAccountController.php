<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Actions\UpdateAccountAction;
use Modules\Auth\Http\Resources\UserResource;

class UpdateAccountController extends Controller
{
    public function __invoke(Request $request, UpdateAccountAction $updateAccount): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'name' => ['nullable', 'string', 'max:160'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);

        $updated = $updateAccount->execute($request->user(), $data);

        return response()->json(['user' => new UserResource($updated)]);
    }
}
