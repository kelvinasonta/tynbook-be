<?php

namespace Modules\Customers\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Modules\Auth\Models\User;
use Modules\Customers\Actions\CreateCustomerAction;
use Modules\Customers\Actions\DeleteCustomerAction;
use Modules\Customers\Actions\ImportCustomersAction;
use Modules\Customers\Actions\QueryCustomersAction;
use Modules\Customers\Actions\UpdateCustomerAction;
use Modules\Customers\Data\CreditCheckData;
use Modules\Customers\Data\CustomerData;
use Modules\Customers\Data\ExportCustomersData;
use Modules\Customers\Data\ImportCustomersData;
use Modules\Customers\Models\Customer;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerService
{
    public function __construct(
        private readonly QueryCustomersAction $queries,
        private readonly CreateCustomerAction $createAction,
        private readonly UpdateCustomerAction $updateAction,
        private readonly DeleteCustomerAction $deleteAction,
        private readonly ImportCustomersAction $importAction,
        private readonly CustomerExportService $exportService,
        private readonly CreditLimitService $creditLimits,
        private readonly EntitlementService $entitlements,
    ) {}

    public function paginateForBusiness(
        Business $business,
        string $search,
        int $perPage,
        ?string $view = null,
        bool $hasEmail = false,
    ): LengthAwarePaginator {
        return $this->queries->paginateForBusiness($business, $search, $perPage, $view, $hasEmail);
    }

    public function create(Business $business, User $actor, CustomerData $data): Customer|JsonResponse
    {
        if (! $this->entitlements->canCreateCustomer($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Starter plan is limited to 50 customers. Upgrade to Business for unlimited customers.',
            ], 402);
        }

        return $this->createAction->execute($business, $actor, $data);
    }

    public function update(Business $business, Customer $customer, User $actor, CustomerData $data, ?string $ipAddress = null): Customer
    {
        return $this->updateAction->execute($business, $customer, $actor, $data, $ipAddress);
    }

    public function delete(Business $business, Customer $customer, User $actor, ?string $ipAddress = null): void
    {
        $this->deleteAction->execute($business, $customer, $actor, $ipAddress);
    }

    /**
     * @return array{headers: list<string>, preview_rows: list<list<string>>, total_rows: int, sheets: list<string>, active_sheet: ?string}
     */
    public function inspectImport(UploadedFile $file, string $encoding = 'auto', ?string $sheetName = null): array
    {
        return $this->importAction->inspect($file, $encoding, $sheetName);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    public function import(Business $business, User $actor, ImportCustomersData $data, ?string $ipAddress = null): array|JsonResponse
    {
        if (! $this->entitlements->canCreateCustomer($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Starter plan is limited to 50 customers. Upgrade to Business for unlimited customers.',
            ], 402);
        }

        return $this->importAction->execute($business, $actor, $data, $ipAddress);
    }

    public function export(Business $business, User $actor, ExportCustomersData $data, ?string $ipAddress = null): StreamedResponse|BinaryFileResponse|JsonResponse
    {
        if (! $this->entitlements->canExportCsv($business)) {
            return response()->json([
                'code' => 'plan_upgrade_required',
                'required_plan' => 'business',
                'message' => 'Excel & CSV exports are available on Business and Enterprise plans.',
            ], 402);
        }

        return $this->exportService->export($business, $actor, $data->toArray(), $ipAddress);
    }

    public function loadProfileWithExposure(Business $business, Customer $customer): Customer
    {
        return $this->queries->loadProfileWithExposure($business, $customer);
    }

    /**
     * @return array<string, mixed>
     */
    public function checkCreditLimit(Business $business, Customer $customer, User $user, CreditCheckData $data): array
    {
        $evaluation = $this->creditLimits->evaluate(
            $business,
            $customer,
            $data->proposedAmountKobo,
            $data->excludeInvoiceId,
        );

        return [
            'credit_check' => $evaluation,
            'is_owner' => $this->creditLimits->isOwner($business, $user),
            'can_override' => $this->creditLimits->canOverrideInMode($business, $user, $evaluation['effective_mode']),
            'requires_owner_approval' => $evaluation['effective_mode'] === CreditLimitService::MODE_OWNER_APPROVAL,
        ];
    }
}
