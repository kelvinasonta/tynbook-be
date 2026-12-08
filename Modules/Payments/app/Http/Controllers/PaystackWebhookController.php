<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Payments\Services\PaystackWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaystackWebhookController extends Controller
{
    public function __construct(
        private readonly PaystackWebhookService $webhookService,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        return $this->webhookService->handle($request);
    }
}
