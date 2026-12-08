<?php

namespace Modules\Finance\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Finance\Http\Requests\BiDashboardRequest;
use Modules\Finance\Services\BusinessIntelligenceService;
use Illuminate\Http\JsonResponse;

class BusinessIntelligenceController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly BusinessIntelligenceService $bi,
    ) {}

    public function dashboard(BiDashboardRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'bi');
        $this->authorizePermission($request, $business, 'reports.view');

        $validated = $request->validated();

        return response()->json(
            $this->bi->dashboard(
                $business,
                $validated['from_date'] ?? null,
                $validated['to_date'] ?? null,
            )
        );
    }
}
