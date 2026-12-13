<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Notifications\Mail\PasswordChangedMail;
use Throwable;

class UpdatePasswordController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['nullable', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'revoke_other_sessions' => ['sometimes', 'boolean'],
        ]);

        if ($user->password && ! Hash::check((string) ($data['current_password'] ?? ''), $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $user->update(['password' => Hash::make($data['password'])]);

        if ($request->boolean('revoke_other_sessions', true)) {
            $currentToken = $user->currentAccessToken();
            $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;
            $user->tokens()
                ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
                ->delete();

            if ($request->hasSession()) {
                $currentSessionId = $request->session()->getId();
                DB::table('sessions')
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $currentSessionId)
                    ->delete();
            }
        }

        try {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            Mail::to($user->email)->queue(new PasswordChangedMail(
                $user,
                now()->utc()->format('M j, Y \a\t H:i \U\T\C'),
                (string) ($request->ip() ?? 'unknown'),
                $frontendBase.'/forgot-password',
            ));
        } catch (Throwable $e) {
            Log::warning('Password change confirmation email failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(['message' => 'Password updated successfully.']);
    }
}
