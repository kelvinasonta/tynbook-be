<?php

namespace Modules\Subscription\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Subscription\Services\EntitlementService;

class PublicPlanController extends Controller
{
    public function __construct(
        private readonly EntitlementService $entitlements,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'currency' => 'NGN',
            'annual_free_months' => 2,
            'plans' => $this->entitlements->publicPlans(),
        ]);
    }
}
