<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Actions\DeleteAccountAction;

class AccountDeletionController extends Controller
{
    public function __invoke(Request $request, DeleteAccountAction $deleteAccount): JsonResponse
    {
        $user = $request->user();

        if ($user->password) {
            $data = $request->validate([
                'current_password' => ['required', 'string'],
            ]);

            if (! Hash::check((string) $data['current_password'], (string) $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Current password is incorrect.'],
                ]);
            }
        }

        if ($user->ownedBusinesses()->exists()) {
            return response()->json([
                'message' => 'Transfer or delete your owned workspaces before closing your account.',
            ], 422);
        }

        $deleteAccount->execute($user, $request->ip());

        return response()->json([
            'message' => 'Your account has been deactivated.',
        ]);
    }
}
