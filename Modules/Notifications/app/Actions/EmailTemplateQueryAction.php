<?php

namespace Modules\Notifications\Actions;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Models\EmailLog;
use Modules\Notifications\Models\EmailTemplate;
use Modules\Workspace\Models\Business;

class EmailTemplateQueryAction
{
    public function findDefaultBySlug(string $slug): EmailTemplate
    {
        return EmailTemplate::whereNull('business_id')
            ->where('slug', $slug)
            ->firstOrFail();
    }

    public function upsertForBusiness(
        int $businessId,
        int $actorId,
        string $slug,
        EmailTemplate $default,
        ?string $name,
        string $subject,
        string $sanitizedBodyHtml,
        bool $isActive,
    ): EmailTemplate {
        return EmailTemplate::updateOrCreate(
            ['business_id' => $businessId, 'slug' => $slug],
            [
                'name' => $name ?? $default->name,
                'category' => $default->category,
                'subject' => $subject,
                'body_html' => $sanitizedBodyHtml,
                'variables' => $default->variables,
                'is_active' => $isActive,
                'updated_by' => $actorId,
            ]
        );
    }

    public function deleteOverride(int $businessId, string $slug): void
    {
        EmailTemplate::where('business_id', $businessId)->where('slug', $slug)->delete();
    }

    /**
     * @return EloquentCollection<int, EmailLog>
     */
    public function latestLogsForBusiness(int $businessId): EloquentCollection
    {
        return EmailLog::where('business_id', $businessId)
            ->latest('id')
            ->limit(100)
            ->get();
    }

    public function findCustomerForBusiness(Business $business, string $rawCustomerId): ?Customer
    {
        return Customer::where('business_id', $business->id)
            ->where(function ($q) use ($rawCustomerId): void {
                $q->where('uuid', $rawCustomerId);
                if (ctype_digit($rawCustomerId)) {
                    $q->orWhere('id', (int) $rawCustomerId);
                }
            })
            ->first();
    }

    /**
     * @return EloquentCollection<int, Customer>
     */
    public function allEmailCustomersForBusiness(Business $business): EloquentCollection
    {
        return Customer::where('business_id', $business->id)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('id')
            ->limit(200)
            ->get();
    }

    /**
     * @param  list<string>  $rawIds
     * @return EloquentCollection<int, Customer>
     */
    public function selectedCustomersForBusiness(Business $business, array $rawIds): EloquentCollection
    {
        $numericIds = array_values(array_filter($rawIds, fn ($v) => ctype_digit((string) $v)));

        return Customer::where('business_id', $business->id)
            ->where(function ($q) use ($rawIds, $numericIds): void {
                $q->whereIn('uuid', $rawIds);
                if ($numericIds !== []) {
                    $q->orWhereIn('id', array_map('intval', $numericIds));
                }
            })
            ->get();
    }
}
