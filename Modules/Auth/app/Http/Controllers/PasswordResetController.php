<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Auth\Http\Requests\ForgotPasswordRequest;
use Modules\Auth\Http\Requests\ResetPasswordRequest;
use Modules\Auth\Data\ForgotPasswordData;
use Modules\Auth\Data\ResetPasswordData;
use Modules\Shared\Data\RequestContextData;
use Modules\Auth\Services\PasswordResetService;

class PasswordResetController extends Controller
{
    public function __construct(
        private readonly PasswordResetService $passwordResets,
    ) {}

    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $data = ForgotPasswordData::fromRequest($request->validated());

        $this->passwordResets->sendResetLink((string) $data->email, $request->ip(), $request->userAgent());

        return response()->json([
            'message' => 'If an account exists for that email, we have sent a password reset link.',
        ]);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {

        $data = ResetPasswordData::fromRequest($request->validated());

        $context = RequestContextData::fromRequest($request);

        $this->passwordResets->resetPassword(
            $data->email,
            $data->token,
            $data->newpassword,
            $context
        );

        return response()->json([
            'message' => 'Your password has been reset successfully. You can now sign in.',
        ]);
    }
}
