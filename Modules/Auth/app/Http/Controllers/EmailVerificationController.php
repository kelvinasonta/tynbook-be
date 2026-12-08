<?php

namespace Modules\Auth\Http\Controllers;

use Modules\Auth\Data\VerifyEmailData;
use App\Http\Controllers\Controller;
use Modules\Auth\Http\Requests\ResendVerificationRequest;
use Modules\Auth\Http\Requests\VerifyEmailRequest;
use Modules\Auth\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;

class EmailVerificationController extends Controller
{
    public function __construct(
        private readonly EmailVerificationService $emailVerificationService,
    ) {}

    public function verify(VerifyEmailRequest $request): JsonResponse
    {
        $data = VerifyEmailData::fromArray($request->validated());
        $user = $this->emailVerificationService->verify($data);

        return response()->json([
            'message' => 'Email verified successfully.',
            'user' => $user,
        ]);
    }

    public function resend(ResendVerificationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $this->emailVerificationService->resend(
            $validated['email'],
            $validated['frontend_url'] ?? null,
        );

        return response()->json([
            'message' => 'If an unverified account exists for that email, a verification link has been sent.',
        ]);
    }
}
