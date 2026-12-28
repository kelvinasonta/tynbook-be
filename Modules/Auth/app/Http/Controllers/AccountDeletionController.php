<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\Auth\Actions\DeleteAccountAction;
use Modules\Auth\Data\DeleteAccountData;
use Modules\Auth\Http\Requests\DeleteAccountRequest;

class AccountDeletionController extends Controller
{
    public function __invoke(DeleteAccountRequest $request, DeleteAccountAction $deleteAccount): JsonResponse
    {
        try {
            $deleteAccount->handleRequest($request->user(), DeleteAccountData::fromRequest($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Your account has been deactivated.',
        ]);
    }
}
