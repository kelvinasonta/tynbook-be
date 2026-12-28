<?php

namespace Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Customers\Actions\BulkDeleteCustomersAction;
use Modules\Customers\Data\CreditCheckData;
use Modules\Customers\Data\CustomerData;
use Modules\Customers\Data\ExportCustomersData;
use Modules\Customers\Data\ImportCustomersData;
use Modules\Customers\Http\Requests\BulkDeleteCustomersRequest;
use Modules\Customers\Http\Requests\CreditCheckRequest;
use Modules\Customers\Http\Requests\ExportCustomersRequest;
use Modules\Customers\Http\Requests\ImportCustomersRequest;
use Modules\Customers\Http\Requests\StoreCustomerRequest;
use Modules\Customers\Http\Requests\UpdateCustomerRequest;
use Modules\Customers\Models\Customer;
use Modules\Customers\Services\CustomerService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly CustomerService $customerService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.view');

        $paginator = $this->customerService->paginateForBusiness(
            $business,
            (string) $request->query('search', ''),
            $this->perPage($request),
            is_string($request->query('view')) ? $request->query('view') : null,
            $request->boolean('has_email'),
        );

        return response()->json([
            'customers' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        $result = $this->customerService->create(
            $business,
            $request->user(),
            CustomerData::fromRequest($request->validated()),
        );

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['customer' => $result], 201);
    }

    public function inspectImport(ImportCustomersRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        return response()->json(
            $this->customerService->inspectImport(
                $request->file('file'),
                (string) ($request->validated('encoding') ?? 'auto'),
                $request->validated('sheet'),
            )
        );
    }

    public function import(ImportCustomersRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        $result = $this->customerService->import(
            $business,
            $request->user(),
            ImportCustomersData::fromRequest($request->file('file'), $request->validated()),
            $request->ip(),
        );

        if ($result instanceof JsonResponse) {
            return $result;
        }

        if ($result['imported_count'] === 0 && $result['updated_count'] === 0 && $result['skipped_count'] === 0 && $result['errors'] !== []) {
            return response()->json([
                'message' => $result['errors'][0],
                ...$result,
            ], 422);
        }

        return response()->json([
            'message' => "Imported {$result['imported_count']} customer(s).",
            ...$result,
        ]);
    }

    public function export(ExportCustomersRequest $request): StreamedResponse|BinaryFileResponse|JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['customers.export', 'reports.export', 'customers.view']);

        return $this->customerService->export(
            $business,
            $request->user(),
            ExportCustomersData::fromRequest($request->validated()),
            $request->ip(),
        );
    }

    public function show(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.view');

        return response()->json([
            'customer' => $this->customerService->loadProfileWithExposure($business, $customer),
        ]);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.edit');

        $updated = $this->customerService->update(
            $business,
            $customer,
            $request->user(),
            CustomerData::fromRequest($request->validated()),
            $request->ip(),
        );

        return response()->json(['customer' => $updated]);
    }

    public function creditCheck(CreditCheckRequest $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.create', 'quotes.send', 'customers.view']);

        return response()->json(
            $this->customerService->checkCreditLimit(
                $business,
                $customer,
                $request->user(),
                CreditCheckData::fromRequest($request->validated()),
            )
        );
    }

    public function destroy(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.delete');

        try {
            $this->customerService->delete($business, $customer, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Customer deleted.']);
    }

    public function bulkDestroy(
        BulkDeleteCustomersRequest $request,
        BulkDeleteCustomersAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.delete');

        $result = $action->execute(
            $business,
            $request->user(),
            $request->validated('ids'),
            $request->ip(),
        );

        $msg = "Deleted {$result['deleted_count']} customer(s).";
        if ($result['skipped_count'] > 0) {
            $msg .= " Skipped {$result['skipped_count']} with existing invoices or quotes.";
        }

        return response()->json([
            'message' => $msg,
            ...$result,
        ]);
    }
}
