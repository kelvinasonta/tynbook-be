<?php

namespace Modules\Crm\Http\Controllers;

use Modules\Crm\Actions\CompleteActivityAction;
use Modules\Crm\Actions\ConvertLeadToCustomerAction;
use Modules\Crm\Actions\CreateActivityAction;
use Modules\Crm\Actions\CreateDealAction;
use Modules\Crm\Actions\CreateLeadAction;
use Modules\Crm\Actions\DeleteDealAction;
use Modules\Crm\Actions\DeleteLeadAction;
use Modules\Crm\Actions\UpdateDealAction;
use Modules\Crm\Actions\UpdateLeadAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Crm\Http\Requests\ConvertLeadRequest;
use Modules\Crm\Http\Requests\StoreActivityRequest;
use Modules\Crm\Http\Requests\StoreDealRequest;
use Modules\Crm\Http\Requests\StoreLeadRequest;
use Modules\Crm\Http\Requests\UpdateDealRequest;
use Modules\Crm\Http\Requests\UpdateLeadRequest;
use Modules\Customers\Models\Customer;
use Modules\Crm\Services\CrmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CrmController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly CrmService $crmService,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        return response()->json($this->crmService->overview());
    }

    public function indexLeads(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        $paginator = $this->crmService->paginateLeads([
            'stage' => $request->query('stage'),
            'source' => $request->query('source'),
            'assigned_to' => $request->query('assigned_to'),
            'has_converted' => $request->has('converted'),
            'converted' => $request->boolean('converted'),
            'search' => $request->query('search', ''),
        ], $this->perPage($request));

        return response()->json([
            'leads' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeLead(StoreLeadRequest $request, CreateLeadAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.create');

        $lead = $action->execute($business, $request->user(), $request->validated());

        return response()->json(['lead' => $lead], 201);
    }

    public function updateLead(UpdateLeadRequest $request, int $leadId, UpdateLeadAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        $lead = $action->execute($business, $leadId, $request->validated());

        return response()->json(['lead' => $lead]);
    }

    public function deleteLead(Request $request, int $leadId, DeleteLeadAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.delete');

        try {
            $action->execute($leadId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Lead deleted.']);
    }

    public function convertLeadToCustomer(ConvertLeadRequest $request, int $leadId, ConvertLeadToCustomerAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        $result = $action->execute($business, $request->user(), $leadId, $request->validated(), $request->ip());

        if ($result['duplicate']) {
            return response()->json([
                'message' => 'This lead has already been converted to a customer.',
                'customer_id' => $result['lead']->converted_customer_id,
            ], 422);
        }

        return response()->json([
            'lead' => $result['lead'],
            'customer' => $result['customer'],
        ], 201);
    }

    public function indexDeals(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        $paginator = $this->crmService->paginateDeals($business, [
            'stage' => $request->query('stage'),
            'customer_id' => $request->query('customer_id'),
            'lead_id' => $request->query('lead_id'),
            'owner_id' => $request->query('owner_id'),
            'search' => $request->query('search', ''),
        ], $this->perPage($request));

        return response()->json([
            'deals' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeDeal(StoreDealRequest $request, CreateDealAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.create');

        $deal = $action->execute($business, $request->user(), $request->validated());

        return response()->json(['deal' => $deal], 201);
    }

    public function updateDeal(UpdateDealRequest $request, int $dealId, UpdateDealAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        $deal = $action->execute($business, $request->user(), $dealId, $request->validated());

        return response()->json(['deal' => $deal]);
    }

    public function deleteDeal(Request $request, int $dealId, DeleteDealAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.delete');

        $action->execute($dealId);

        return response()->json(['message' => 'Deal deleted.']);
    }

    public function indexActivities(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        $paginator = $this->crmService->paginateActivities([
            'entity_type' => $request->query('entity_type'),
            'entity_id' => $request->query('entity_id'),
            'activity_type' => $request->query('activity_type'),
            'pending_only' => $request->boolean('pending_only'),
        ], $this->perPage($request));

        return response()->json([
            'activities' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeActivity(StoreActivityRequest $request, CreateActivityAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.create');

        $activity = $action->execute($business, $request->user(), $request->validated());

        return response()->json(['activity' => $activity], 201);
    }

    public function completeActivity(Request $request, int $activityId, CompleteActivityAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        return response()->json(['activity' => $action->execute($activityId)]);
    }

    public function customerStatement(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.view');

        return response()->json($this->crmService->customerStatement($business, $customer));
    }
}
