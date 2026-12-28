<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Notifications\Actions\SendTestWhatsAppAction;
use Modules\Notifications\Http\Requests\SendTestWhatsAppRequest;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;

class WhatsAppIntegrationController extends Controller
{
    use ResolvesBusiness;

    public function sendTest(
        SendTestWhatsAppRequest $request,
        SendTestWhatsAppAction $action,
        AuditLogger $audit,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.manage', 'integrations.manage']);

        $validated = $request->validated();
        $outcome = $action->handle(
            business: $business,
            rawPhone: (string) $validated['to_phone'],
            customMessage: $validated['message'] ?? null,
        );

        $audit->log(
            $business,
            $request->user(),
            'integrations.whatsapp.test',
            $business,
            [
                'mode' => $outcome['mode'],
                'success' => $outcome['success'],
                'status' => $outcome['result']->status,
            ],
            $request->ip(),
        );

        if (! $outcome['success']) {
            return response()->json([
                'message' => $outcome['result']->errorMessage ?: 'WhatsApp test dispatch failed.',
                'error' => $outcome['result']->errorMessage,
                'mode' => $outcome['mode'],
                'phone_number_id' => $outcome['phone_number_id'],
                'status' => $outcome['result']->status,
            ], 422);
        }

        return response()->json([
            'message' => 'Test WhatsApp message sent successfully.',
            'wamid' => $outcome['result']->providerMessageId,
            'mode' => $outcome['mode'],
            'phone_number_id' => $outcome['phone_number_id'],
            'to_phone' => $outcome['to_phone'],
            'status' => $outcome['result']->status,
        ]);
    }
}
