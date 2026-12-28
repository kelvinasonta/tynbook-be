<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Crm\Data\ActivityFilterData;
use Modules\Crm\Data\CrmPayloadData;
use Modules\Crm\Data\DealFilterData;
use Modules\Crm\Data\LeadFilterData;
use Modules\Crm\Http\Requests\ConvertLeadRequest;
use Modules\Crm\Http\Requests\StoreActivityRequest;
use Modules\Crm\Http\Requests\StoreDealRequest;
use Modules\Crm\Http\Requests\StoreLeadRequest;
use Modules\Crm\Http\Requests\UpdateDealRequest;
use Modules\Crm\Http\Requests\UpdateLeadRequest;
use Modules\Crm\Services\CrmService;
use Modules\Customers\Models\Customer;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;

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

        $paginator = $this->crmService->paginateLeads($business, new LeadFilterData(
            stage: is_string($request->query('stage')) ? $request->query('stage') : null,
            source: is_string($request->query('source')) ? $request->query('source') : null,
            assignedTo: is_scalar($request->query('assigned_to')) ? (string) $request->query('assigned_to') : null,
            hasConverted: $request->has('converted'),
            converted: $request->boolean('converted'),
            search: (string) $request->query('search', ''),
            perPage: $this->perPage($request),
        ));

        return response()->json([
            'leads' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function showLead(Request $request, int $leadId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        return response()->json($this->crmService->showLead($business, $leadId));
    }

    public function storeLead(StoreLeadRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.create');

        $lead = $this->crmService->createLead(
            $business,
            $request->user(),
            CrmPayloadData::fromRequest($request->validated()),
        );

        return response()->json(['lead' => $lead], 201);
    }

    public function updateLead(UpdateLeadRequest $request, int $leadId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        $lead = $this->crmService->updateLead(
            $business,
            $leadId,
            CrmPayloadData::fromRequest($request->validated()),
        );

        return response()->json(['lead' => $lead]);
    }

    public function deleteLead(Request $request, int $leadId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.delete');

        try {
            $this->crmService->deleteLead($leadId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Lead deleted.']);
    }

    public function convertLeadToCustomer(ConvertLeadRequest $request, int $leadId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        $result = $this->crmService->convertLeadToCustomer(
            $business,
            $request->user(),
            $leadId,
            CrmPayloadData::fromRequest($request->validated()),
            $request->ip(),
        );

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

        $paginator = $this->crmService->paginateDeals($business, new DealFilterData(
            stage: is_string($request->query('stage')) ? $request->query('stage') : null,
            customerId: is_scalar($request->query('customer_id')) ? (string) $request->query('customer_id') : null,
            leadId: is_scalar($request->query('lead_id')) ? (string) $request->query('lead_id') : null,
            ownerId: is_scalar($request->query('owner_id')) ? (string) $request->query('owner_id') : null,
            search: (string) $request->query('search', ''),
            perPage: $this->perPage($request),
        ));

        return response()->json([
            'deals' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function showDeal(Request $request, int $dealId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        return response()->json($this->crmService->showDeal($business, $dealId));
    }

    public function storeDeal(StoreDealRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.create');

        $deal = $this->crmService->createDeal(
            $business,
            $request->user(),
            CrmPayloadData::fromRequest($request->validated()),
        );

        return response()->json(['deal' => $deal], 201);
    }

    public function updateDeal(UpdateDealRequest $request, int $dealId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        $deal = $this->crmService->updateDeal(
            $business,
            $request->user(),
            $dealId,
            CrmPayloadData::fromRequest($request->validated()),
        );

        return response()->json(['deal' => $deal]);
    }

    public function deleteDeal(Request $request, int $dealId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.delete');

        $this->crmService->deleteDeal($dealId);

        return response()->json(['message' => 'Deal deleted.']);
    }

    public function indexActivities(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.view');

        $paginator = $this->crmService->paginateActivities($business, new ActivityFilterData(
            entityType: is_string($request->query('entity_type')) ? $request->query('entity_type') : null,
            entityId: is_scalar($request->query('entity_id')) ? (string) $request->query('entity_id') : null,
            activityType: is_string($request->query('activity_type')) ? $request->query('activity_type') : null,
            pendingOnly: $request->boolean('pending_only'),
            search: (string) $request->query('search', ''),
            perPage: $this->perPage($request),
        ));

        return response()->json([
            'activities' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function storeActivity(StoreActivityRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.create');

        $activity = $this->crmService->createActivity(
            $business,
            $request->user(),
            CrmPayloadData::fromRequest($request->validated()),
        );

        return response()->json(['activity' => $activity], 201);
    }

    public function completeActivity(Request $request, int $activityId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'crm');
        $this->authorizePermission($request, $business, 'crm.edit');

        return response()->json(['activity' => $this->crmService->completeActivity($activityId)]);
    }

    public function customerStatement(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.view');

        return response()->json($this->crmService->customerStatement($business, $customer));
    }
}
