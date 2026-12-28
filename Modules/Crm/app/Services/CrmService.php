<?php

namespace Modules\Crm\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Auth\Models\User;
use Modules\Crm\Actions\CompleteActivityAction;
use Modules\Crm\Actions\ConvertLeadToCustomerAction;
use Modules\Crm\Actions\CreateActivityAction;
use Modules\Crm\Actions\CreateDealAction;
use Modules\Crm\Actions\CreateLeadAction;
use Modules\Crm\Actions\DeleteDealAction;
use Modules\Crm\Actions\DeleteLeadAction;
use Modules\Crm\Actions\QueryCrmAction;
use Modules\Crm\Actions\UpdateDealAction;
use Modules\Crm\Actions\UpdateLeadAction;
use Modules\Crm\Data\ActivityFilterData;
use Modules\Crm\Data\CrmPayloadData;
use Modules\Crm\Data\DealFilterData;
use Modules\Crm\Data\LeadFilterData;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Crm\Models\CrmActivity;
use Modules\Crm\Models\Deal;
use Modules\Crm\Models\Lead;
use Modules\Shared\Services\Money;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\WorkflowEngineService;

class CrmService
{
    public function __construct(
        private readonly WorkflowEngineService $workflows,
        private readonly InAppNotificationService $notifications,
        private readonly QueryCrmAction $queries,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        return $this->queries->overview();
    }

    public function paginateLeads(Business $business, LeadFilterData $filter): LengthAwarePaginator
    {
        return $this->queries->paginateLeads($business, $filter);
    }

    /**
     * @return array<string, mixed>
     */
    public function showLead(Business $business, int $leadId): array
    {
        return $this->queries->showLead($business, $leadId);
    }

    public function createLead(Business $business, User $actor, CrmPayloadData $data): Lead
    {
        return app(CreateLeadAction::class)->execute($business, $actor, $data->attributes);
    }

    public function updateLead(Business $business, int $leadId, CrmPayloadData $data): Lead
    {
        return app(UpdateLeadAction::class)->execute($business, $leadId, $data->attributes);
    }

    public function deleteLead(int $leadId): void
    {
        app(DeleteLeadAction::class)->execute($leadId);
    }

    /**
     * @return array{duplicate: bool, lead: Lead, customer: Customer|null}
     */
    public function convertLeadToCustomer(Business $business, User $actor, int $leadId, CrmPayloadData $data, ?string $ipAddress = null): array
    {
        return app(ConvertLeadToCustomerAction::class)->execute($business, $actor, $leadId, $data->attributes, $ipAddress);
    }

    public function paginateDeals(Business $business, DealFilterData $filter): LengthAwarePaginator
    {
        return $this->queries->paginateDeals($business, $filter);
    }

    /**
     * @return array<string, mixed>
     */
    public function showDeal(Business $business, int $dealId): array
    {
        return $this->queries->showDeal($business, $dealId);
    }

    public function createDeal(Business $business, User $actor, CrmPayloadData $data): Deal
    {
        return app(CreateDealAction::class)->execute($business, $actor, $data->attributes);
    }

    public function updateDeal(Business $business, User $actor, int $dealId, CrmPayloadData $data): Deal
    {
        return app(UpdateDealAction::class)->execute($business, $actor, $dealId, $data->attributes);
    }

    public function deleteDeal(int $dealId): void
    {
        app(DeleteDealAction::class)->execute($dealId);
    }

    public function paginateActivities(Business $business, ActivityFilterData $filter): LengthAwarePaginator
    {
        return $this->queries->paginateActivities($business, $filter);
    }

    public function createActivity(Business $business, User $actor, CrmPayloadData $data): CrmActivity
    {
        return app(CreateActivityAction::class)->execute($business, $actor, $data->attributes);
    }

    public function completeActivity(int $activityId): CrmActivity
    {
        return app(CompleteActivityAction::class)->execute($activityId);
    }

    /**
     * @return array<string, mixed>
     */
    public function customerStatement(Business $business, Customer $customer): array
    {
        return $this->queries->customerStatement($business, $customer);
    }

    public function dispatchDealWonEvents(Business $business, Deal $deal, mixed $actor): void
    {
        $this->workflows->trigger($business, 'deal.won', [
            'entity_type' => 'deal',
            'entity_id' => $deal->id,
            'deal_id' => $deal->id,
            'title' => $deal->title,
            'stage' => $deal->stage,
            'value_kobo' => $deal->value_kobo,
            'amount_kobo' => $deal->value_kobo,
            'amount' => Money::formatNaira((int) $deal->value_kobo),
            'customer_id' => $deal->customer_id,
            'notify_user_id' => $deal->owner_id ?? $business->owner_id,
        ], $actor);

        $this->notifications->notify(
            $business,
            'deal.won',
            "Deal Won: {$deal->title}",
            "Deal \"{$deal->title}\" closed won for ".Money::formatNaira((int) $deal->value_kobo).'.',
            $deal->owner_id ?? $business->owner_id,
            $actor?->id,
            'success',
            '/crm',
            'deal',
            $deal->id,
            [
                'deal_id' => $deal->id,
                'value_kobo' => $deal->value_kobo,
                'customer_id' => $deal->customer_id,
            ]
        );

        $this->notifications->pulse($business, 'deal.won', [
            'deal_id' => $deal->id,
            'title' => $deal->title,
            'value_kobo' => $deal->value_kobo,
            'customer_id' => $deal->customer_id,
        ]);
    }

    public function assertUserInBusiness(Business $business, int $userId, string $field): void
    {
        $this->queries->assertUserInBusiness($business, $userId, $field);
    }
}
