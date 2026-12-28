<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payments\Services\BachsWebhookService;

class BachsWebhookController extends Controller
{
    public function __construct(
        private readonly BachsWebhookService $webhooks,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        return $this->webhooks->handle($request);
    }
}
