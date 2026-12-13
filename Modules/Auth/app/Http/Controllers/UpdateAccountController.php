<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Http\Resources\UserResource;

class UpdateAccountController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'name' => ['nullable', 'string', 'max:160'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);

        $firstName = isset($data['first_name']) ? trim($data['first_name']) : $user->first_name;
        $lastName = isset($data['last_name']) ? trim($data['last_name']) : $user->last_name;
        $composed = trim(($firstName ?? '').' '.($lastName ?? ''));
        $name = isset($data['name']) && trim($data['name']) !== ''
            ? trim($data['name'])
            : ($composed !== '' ? $composed : $user->name);

        $user->update([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'name' => $name,
            'timezone' => $data['timezone'] ?? $user->timezone,
        ]);

        return response()->json(['user' => new UserResource($user->fresh())]);
    }
}
