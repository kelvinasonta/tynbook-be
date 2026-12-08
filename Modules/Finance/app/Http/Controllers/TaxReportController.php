<?php

namespace Modules\Finance\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Finance\Http\Requests\TaxSummaryRequest;
use Modules\Finance\Services\TaxReportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TaxReportController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly TaxReportService $taxReports,
    ) {}

    public function summary(TaxSummaryRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'reports.view');

        $validated = $request->validated();

        return response()->json(
            $this->taxReports->summary(
                $business,
                $validated['from_date'] ?? null,
                $validated['to_date'] ?? null,
            )
        );
    }

    public function exportCsv(TaxSummaryRequest $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['reports.export', 'invoices.export']);

        $validated = $request->validated();

        return $this->taxReports->exportCsv(
            $business,
            $request->user(),
            (string) $request->query('report_type', 'accountant_vat_wht'),
            $validated['from_date'] ?? null,
            $validated['to_date'] ?? null,
            $request->ip(),
            (string) $request->query('format', 'csv'),
        );
    }
}
