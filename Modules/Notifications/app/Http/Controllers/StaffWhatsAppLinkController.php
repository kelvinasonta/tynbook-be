<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Auth\Http\Resources\UserResource;
use Modules\Notifications\Actions\SendStaffOtpAction;
use Modules\Notifications\Actions\UnlinkStaffWhatsAppAction;
use Modules\Notifications\Actions\VerifyStaffOtpAction;
use Modules\Notifications\Http\Requests\RequestStaffWhatsAppOtpRequest;
use Modules\Notifications\Http\Requests\VerifyStaffWhatsAppOtpRequest;
use Modules\Shared\Services\AuditLogger;

class StaffWhatsAppLinkController extends Controller
{
    public function requestOtp(
        RequestStaffWhatsAppOtpRequest $request,
        SendStaffOtpAction $action,
    ): JsonResponse {
        $user = $request->user();
        $business = $user->activeBusiness();

        try {
            $outcome = $action->handle($user, $business, (string) $request->validated()['phone']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! $outcome['result']->success) {
            return response()->json([
                'message' => $outcome['result']->errorMessage ?: 'Unable to send WhatsApp verification OTP.',
            ], 422);
        }

        return response()->json([
            'message' => 'OTP sent to your WhatsApp number.',
            'phone' => $outcome['phone'],
            'expires_in' => $outcome['expires_in'],
        ]);
    }

    public function verifyOtp(
        VerifyStaffWhatsAppOtpRequest $request,
        VerifyStaffOtpAction $action,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $request->user();
        $business = $user->activeBusiness();
        $validated = $request->validated();

        try {
            $updated = $action->handle(
                user: $user,
                business: $business,
                rawPhone: (string) $validated['phone'],
                code: (string) $validated['code'],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($business) {
            $audit->log($business, $updated, 'account.whatsapp_linked', $updated, [
                'whatsapp_phone' => $updated->whatsapp_phone,
            ], $request->ip());
        }

        return response()->json([
            'message' => 'WhatsApp number linked to your account.',
            'whatsapp_phone' => $updated->whatsapp_phone,
            'verified_at' => $updated->whatsapp_verified_at?->toIso8601String(),
            'user' => (new UserResource($updated))->toArray($request),
        ]);
    }

    public function unlink(Request $request, UnlinkStaffWhatsAppAction $action): JsonResponse
    {
        $user = $request->user();
        $action->execute($user, $user->activeBusiness(), $request->ip());

        return response()->json(null, 204);
    }
}
