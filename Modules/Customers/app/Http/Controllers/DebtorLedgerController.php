<?php

namespace Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Customers\Data\DebtorLedgerFilterData;
use Modules\Customers\Models\Customer;
use Modules\Customers\Services\DebtorLedgerService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DebtorLedgerController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly DebtorLedgerService $ledgerService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'reports.view');

        $result = $this->ledgerService->paginateDebtors(
            $business,
            new DebtorLedgerFilterData(
                search: (string) $request->query('search', ''),
                bucket: (string) $request->query('bucket', 'all'),
                sort: (string) $request->query('sort', 'overdue_desc'),
                perPage: $this->perPage($request, 15, 100),
                page: (int) $request->integer('page', 1),
            ),
        );

        return response()->json([
            'summary' => $result['summary'],
            'debtors' => $result['paginator']->items(),
            'meta' => $this->paginationMeta($result['paginator']),
        ]);
    }

    public function statement(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['reports.view', 'payments.view', 'customers.view']);

        return response()->json(
            $this->ledgerService->customerStatement($business, $customer)
        );
    }

    public function exportCsv(Request $request, AuditLogger $audit): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['reports.export', 'reports.view', 'customers.export']);

        $format = (string) $request->query('format', 'csv');
        $audit->log($business, $request->user(), 'export.debtors_csv', null, ['format' => $format], $request->ip());

        return $this->ledgerService->streamCsvExport($business, $format);
    }
}
