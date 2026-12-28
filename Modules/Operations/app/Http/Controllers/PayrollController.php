<?php

namespace Modules\Operations\Http\Controllers;

use Modules\Operations\Actions\QueryOperationsAction;
use Modules\Operations\Data\OperationsPayloadData;
use Modules\Operations\Http\Requests\MarkPayrollPaidRequest;
use Modules\Operations\Http\Requests\StorePayrollRunRequest;
use Modules\Operations\Http\Requests\UpdateEmployeeCompensationRequest;
use Modules\Operations\Http\Requests\UpdatePayrollItemRequest;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Operations\Services\OperationsService;
use Modules\Operations\Services\PayrollService;
use Modules\Operations\Models\PayrollRun;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly PayrollService $payroll,
        private readonly OperationsService $operations,
        private readonly QueryOperationsAction $queries,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.view');

        $runs = $this->queries->listPayrollRuns();
        $employees = $this->operations->listEmployees($business);

        return response()->json([
            'payroll_runs' => $runs,
            'employees' => $employees,
        ]);
    }

    public function updateCompensation(UpdateEmployeeCompensationRequest $request, int $userId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        $data = OperationsPayloadData::fromRequest($request->validated());

        try {
            return response()->json([
                'profile' => $this->payroll->updateCompensation($business, $request->user(), $userId, $data->attributes, $request->ip()),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function storeRun(StorePayrollRunRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        $data = OperationsPayloadData::fromRequest($request->validated());

        try {
            return response()->json([
                'payroll_run' => $this->payroll->createRun($business, $request->user(), $data->attributes, $request->ip()),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateItem(UpdatePayrollItemRequest $request, int $runId, int $itemId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        $data = OperationsPayloadData::fromRequest($request->validated());

        try {
            return response()->json([
                'payroll_run' => $this->payroll->updatePayrollItem($runId, $itemId, $data->attributes),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function approveRun(Request $request, int $runId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.approve');

        try {
            return response()->json([
                'payroll_run' => $this->payroll->approveRun($business, $request->user(), $runId, $request->ip()),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function markPaid(MarkPayrollPaidRequest $request, int $runId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.pay');

        $data = OperationsPayloadData::fromRequest($request->validated());
        $recordExpense = (bool) ($data->attributes['record_expense'] ?? true);

        try {
            return response()->json([
                'payroll_run' => $this->payroll->markPaid($business, $request->user(), $runId, $recordExpense, $request->ip()),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroyRun(Request $request, int $runId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        try {
            $this->payroll->deleteRun($business, $request->user(), $runId, $request->ip());

            return response()->json(['message' => 'Payroll run deleted.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function exportRun(Request $request, int $runId): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.view');

        $run = PayrollRun::with('items')->findOrFail($runId);
        $format = strtolower((string) $request->query('format', 'csv'));
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            $format = 'csv';
        }
        $safeRunNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($run->run_number ?: "run-{$run->id}")), '-');
        $baseFilename = PlatformBrand::slug().'-payroll-'.strtolower($safeRunNumber).'-bank-schedule';

        return SpreadsheetExporter::downloadFromCsvWriter($baseFilename, 'Bank Schedule', $format, function ($out) use ($run): void {
            fputcsv($out, [
                'Employee',
                'Bank',
                'Account Number',
                'Gross (NGN)',
                'PAYE (NGN)',
                'Pension (NGN)',
                'NHF (NGN)',
                'Other Deductions (NGN)',
                'Net Pay (NGN)',
            ]);
            foreach ($run->items ?? [] as $item) {
                fputcsv($out, [
                    SecurityHelpers::sanitizeCsvCell($item->employee_name),
                    SecurityHelpers::sanitizeCsvCell($item->bank_name ?? ''),
                    SecurityHelpers::sanitizeCsvCell($item->bank_account_number ?? ''),
                    number_format(((int) $item->gross_pay_kobo) / 100, 2, '.', ''),
                    number_format(((int) $item->paye_tax_kobo) / 100, 2, '.', ''),
                    number_format(((int) $item->pension_employee_kobo) / 100, 2, '.', ''),
                    number_format(((int) $item->nhf_kobo) / 100, 2, '.', ''),
                    number_format(((int) $item->other_deductions_kobo) / 100, 2, '.', ''),
                    number_format(((int) $item->net_pay_kobo) / 100, 2, '.', ''),
                ]);
            }
        });
    }
}
