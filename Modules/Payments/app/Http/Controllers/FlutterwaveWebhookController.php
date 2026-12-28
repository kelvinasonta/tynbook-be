<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payments\Services\FlutterwaveWebhookService;

class FlutterwaveWebhookController extends Controller
{
    public function __construct(
        private readonly FlutterwaveWebhookService $webhooks,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        return $this->webhooks->handle($request);
    }
}
