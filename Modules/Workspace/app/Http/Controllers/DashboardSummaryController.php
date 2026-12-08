<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Services\DashboardSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardSummaryController extends Controller
{
    use ResolvesBusiness;

    public function __invoke(Request $request, DashboardSummaryService $service): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'dashboard.view');

        return response()->json($service->summary($business));
    }
}
