<?php

namespace Modules\Customers\Http\Controllers;

use Modules\Customers\Actions\CreateCustomerAction;
use Modules\Customers\Actions\DeleteCustomerAction;
use Modules\Customers\Actions\ImportCustomersAction;
use Modules\Customers\Actions\UpdateCustomerAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Customers\Http\Requests\CreditCheckRequest;
use Modules\Customers\Http\Requests\ImportCustomersRequest;
use Modules\Customers\Http\Requests\StoreCustomerRequest;
use Modules\Customers\Http\Requests\UpdateCustomerRequest;
use Modules\Customers\Models\Customer;
use Modules\Customers\Services\CustomerExportService;
use Modules\Customers\Services\CustomerService;
use Modules\Subscription\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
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
        );

        return response()->json([
            'customers' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreCustomerRequest $request, CreateCustomerAction $action, EntitlementService $entitlements): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        if (! $entitlements->canCreateCustomer($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Starter plan is limited to 50 customers. Upgrade to Business for unlimited customers.',
            ], 402);
        }

        $customer = $action->execute($business, $request->user(), $request->validated());

        return response()->json(['customer' => $customer], 201);
    }

    public function inspectImport(ImportCustomersRequest $request, ImportCustomersAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        return response()->json(
            $action->inspect(
                $request->file('file'),
                (string) ($request->validated('encoding') ?? 'auto'),
                $request->validated('sheet'),
            )
        );
    }

    public function import(ImportCustomersRequest $request, ImportCustomersAction $action, EntitlementService $entitlements): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'customers.create');

        if (! $entitlements->canCreateCustomer($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Starter plan is limited to 50 customers. Upgrade to Business for unlimited customers.',
            ], 402);
        }

        $rawMap = $request->validated('field_map');
        $fieldMap = is_string($rawMap) && $rawMap !== '' ? json_decode($rawMap, true) : null;

        $result = $action->execute(
            $business,
            $request->user(),
            $request->file('file'),
            $request->ip(),
            (string) ($request->validated('encoding') ?? 'auto'),
            (string) ($request->validated('duplicate_mode') ?? 'skip'),
            is_array($fieldMap) ? $fieldMap : null,
            $request->validated('sheet'),
        );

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

    public function export(Request $request, CustomerExportService $exportService, EntitlementService $entitlements): StreamedResponse|BinaryFileResponse|JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['customers.export', 'reports.export', 'customers.view']);

        if (! $entitlements->canExportCsv($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Excel & CSV exports are available on Business and Enterprise plans.',
            ], 402);
        }

        $validated = $request->validate([
            'format' => ['nullable', 'in:csv,xlsx'],
            'segment' => ['nullable', 'in:all,active,owing,business,individual,portal'],
            'limit' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'sort' => ['nullable', 'in:newest,name_asc,balance_desc'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string'],
        ]);

        return $exportService->export($business, $request->user(), $validated, $request->ip());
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

    public function update(UpdateCustomerRequest $request, Customer $customer, UpdateCustomerAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.edit');

        $updated = $action->execute($business, $customer, $request->user(), $request->validated(), $request->ip());

        return response()->json(['customer' => $updated]);
    }

    public function creditCheck(CreditCheckRequest $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizeAnyPermission($request, $business, ['invoices.create', 'quotes.send', 'customers.view']);

        $validated = $request->validated();

        return response()->json(
            $this->customerService->checkCreditLimit(
                $business,
                $customer,
                $request->user(),
                (int) $validated['proposed_amount_kobo'],
                $validated['exclude_invoice_id'] ?? null,
            )
        );
    }

    public function destroy(Request $request, Customer $customer, DeleteCustomerAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.delete');

        try {
            $action->execute($business, $customer, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Customer deleted.']);
    }
}
