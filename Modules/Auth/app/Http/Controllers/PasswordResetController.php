<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Services\PasswordResetService;

class PasswordResetController extends Controller
{
    public function __construct(
        private readonly PasswordResetService $passwordResets,
    ) {}

    public function forgot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $this->passwordResets->sendResetLink((string) $validated['email']);

        return response()->json([
            'message' => 'If an account exists for that email, we have sent a password reset link.',
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'min:16', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $this->passwordResets->resetPassword(
            (string) $validated['email'],
            (string) $validated['token'],
            (string) $validated['password'],
            $request->ip(),
        );

        return response()->json([
            'message' => 'Your password has been reset successfully. You can now sign in.',
        ]);
    }
}
