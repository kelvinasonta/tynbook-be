<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\Auth\Data\UpdatePasswordData;
use Modules\Auth\Http\Requests\UpdatePasswordRequest;
use Modules\Auth\Services\UpdatePasswordService;

class UpdatePasswordController extends Controller
{
    public function __construct(
        private readonly UpdatePasswordService $passwordService,
    ) {}

    public function __invoke(UpdatePasswordRequest $request): JsonResponse
    {
        try {
            $this->passwordService->handle(
                $request->user(),
                UpdatePasswordData::fromRequest($request),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Password updated successfully.']);
    }
}
