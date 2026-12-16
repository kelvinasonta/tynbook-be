<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Auth\Actions\UpdatePasswordAction;
use Modules\Auth\Events\PasswordChangedEvent;
use Modules\Auth\Exceptions\SameAsOldPasswordException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\DateHelpers;
use Throwable;

class UpdatePasswordController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly UpdatePasswordAction $updatePassword,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['nullable', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'revoke_other_sessions' => ['sometimes', 'boolean'],
        ]);

        if ($user->password && ! Hash::check((string) ($data['current_password'] ?? ''), $user->password)) {
            $this->logPasswordChange($user, 'failed', $request, 'invalid_current_password');

            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        if ($user->password && Hash::check((string) $data['password'], (string) $user->password)) {
            $this->logPasswordChange($user, 'failed', $request, 'same_as_old_password');

            throw new SameAsOldPasswordException(field: 'password');
        }

        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        $this->updatePassword->execute(
            $user,
            (string) $data['password'],
            $request->boolean('revoke_other_sessions', true),
            $currentTokenId,
            $currentSessionId,
        );

        $this->logPasswordChange($user, 'succeeded', $request);

        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            PasswordChangedEvent::dispatch(
                $user,
                DateHelpers::formatUtcTimestamp(),
                (string) ($request->ip() ?? 'unknown'),
                $frontendBase . '/forgot-password',
            );
        } catch (Throwable $e) {
            Log::warning('Password change confirmation event dispatch failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(['message' => 'Password updated successfully.']);
    }

    private function logPasswordChange(User $user, string $outcome, Request $request, ?string $reason = null): void
    {
        $action = "auth.password_change.{$outcome}";
        $metadata = array_filter([
            'outcome' => $outcome,
            'successful' => $outcome === 'succeeded',
            'failure_reason' => $reason,
            'user_agent' => $request->userAgent() ? Str::limit((string) $request->userAgent(), 512, '') : null,
        ], static fn (mixed $value): bool => $value !== null);

        try {
            $this->auditLogger->log(null, $user, $action, $user, $metadata, $request->ip());
        } catch (Throwable $e) {
            Log::warning('Failed to persist password change audit log', [
                'action' => $action,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
