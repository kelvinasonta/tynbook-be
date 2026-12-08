<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Services\RoleService;
use Modules\Workspace\Services\DataExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataExportController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly DataExportService $exportService,
    ) {}

    public function customersCsv(Request $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['customers.export', 'reports.export', 'customers.view']);

        return $this->exportService->exportCustomersCsv($business, $request->user(), $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function invoicesCsv(Request $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.export', 'reports.export']);

        return $this->exportService->exportInvoicesCsv($business, $request->user(), $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function transactionsCsv(Request $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['payments.export', 'reports.export', 'payments.view']);

        return $this->exportService->exportTransactionsCsv($business, $request->user(), $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function expensesCsv(Request $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['expenses.view', 'reports.export']);

        return $this->exportService->exportExpensesCsv($business, $request->user(), $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function financialReportCsv(Request $request): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['reports.export', 'reports.view', 'invoices.export']);

        return $this->exportService->exportFinancialReportCsv($business, $request->user(), $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function documentsZip(Request $request): BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['documents.view', 'settings.manage']);

        return $this->exportService->exportDocumentsZip($business, $request->user(), $request->ip());
    }

    public function fullArchiveZip(Request $request, RoleService $roles): BinaryFileResponse
    {
        $business = $this->business($request);
        $user = $request->user();
        $role = $this->roleInBusiness($request, $business);

        abort_unless(
            $role === 'owner'
            || (int) $business->owner_id === (int) $user->id
            || $roles->hasPermission($business, $user, 'settings.manage'),
            403,
            'Only the organization owner or workspace administrator can download a full data export.'
        );

        return $this->exportService->exportFullArchiveZip($business, $user, $request->ip());
    }
}
