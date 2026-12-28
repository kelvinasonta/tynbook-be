<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Notifications\Services\WhatsAppWebhookService;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly WhatsAppWebhookService $webhooks,
    ) {}

    public function verify(Request $request): Response
    {
        $challenge = $this->webhooks->verifySubscription(
            mode: (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? ''),
            verifyToken: (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? ''),
            challenge: (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? ''),
        );

        if ($challenge === null) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function handle(Request $request): JsonResponse
    {
        $entries = $request->input('entry', []);
        if (is_array($entries)) {
            $this->webhooks->dispatchEntries($entries);
        }

        return response()->json(['status' => 'accepted']);
    }
}
