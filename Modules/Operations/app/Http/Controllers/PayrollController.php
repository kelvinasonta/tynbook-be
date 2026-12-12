<?php

namespace Modules\Operations\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Shared\Models\Tenant\PayrollRun;
use Modules\Operations\Services\OperationsService;
use Modules\Operations\Services\PayrollService;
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
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.view');

        $runs = PayrollRun::with('items')->latest('id')->limit(100)->get();
        $employees = $this->operations->listEmployees($business);

        return response()->json([
            'payroll_runs' => $runs,
            'employees' => $employees,
        ]);
    }

    public function updateCompensation(Request $request, int $userId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        $data = $request->validate([
            'base_salary_kobo' => ['required', 'integer', 'min:0'],
            'housing_allowance_kobo' => ['nullable', 'integer', 'min:0'],
            'transport_allowance_kobo' => ['nullable', 'integer', 'min:0'],
            'other_allowance_kobo' => ['nullable', 'integer', 'min:0'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_number' => ['nullable', 'string', 'max:32'],
            'bank_account_name' => ['nullable', 'string', 'max:120'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'pension_pin' => ['nullable', 'string', 'max:64'],
            'paye_enabled' => ['sometimes', 'boolean'],
            'pension_enabled' => ['sometimes', 'boolean'],
            'nhf_enabled' => ['sometimes', 'boolean'],
        ]);

        try {
            return response()->json([
                'profile' => $this->payroll->updateCompensation($business, $request->user(), $userId, $data, $request->ip()),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function storeRun(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'pay_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer', 'min:1'],
        ]);

        try {
            return response()->json([
                'payroll_run' => $this->payroll->createRun($business, $request->user(), $data, $request->ip()),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateItem(Request $request, int $runId, int $itemId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.create');

        $data = $request->validate([
            'bonus_kobo' => ['nullable', 'integer', 'min:0'],
            'other_deductions_kobo' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            return response()->json([
                'payroll_run' => $this->payroll->updatePayrollItem($runId, $itemId, $data),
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

    public function markPaid(Request $request, int $runId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'payroll.pay');

        $request->validate([
            'record_expense' => ['sometimes', 'boolean'],
        ]);

        $recordExpense = $request->boolean('record_expense', true);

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
        $baseFilename = 'tynbook-payroll-'.strtolower($safeRunNumber).'-bank-schedule';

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
